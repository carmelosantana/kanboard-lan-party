<?php
namespace Kanboard\Plugin\LanParty\Model;

use Closure;
use PDO;

/** Players are addressed by their issuing host and stable home player ID, never a username. */
final class Friendship
{
    public function __construct(
        private readonly PeerStore $store,
        private readonly PeerDirectory $directory,
        private readonly ?Closure $clock = null,
    ) {
    }

    /** Authorization for room.read and room.join. Caller holds the authenticated peer lock. */
    public function mutual(string $peer, int $hostUser, string $player): bool
    {
        return $this->generation($peer,$hostUser,$player) !== null;
    }

    /** Shared friendship generation, independent of direction. */
    public function generation(string $peer, int $user, string $player): ?string
    {
        $row = $this->find($peer,$user,$player);
        if (!$row || !$row['local_yes'] || !$row['remote_yes'] || $row['blocked']) {
            return null;
        }
        $versions = [(int) $row['local_rev'], (int) $row['remote_rev']];
        if (strcmp($this->directory->origin,$peer) > 0) {
            $versions = array_reverse($versions);
        }
        return hash('sha256',json_encode([$row['generation'],...$versions]));
    }

    public function knownPlayer(int $user): ?string
    {
        return $this->store->query('SELECT player_id FROM lanparty_home_players WHERE user_id=?',[$user])->fetchColumn() ?: null;
    }

    public function player(int $user): ?string
    {
        return $this->store->transaction(function () use ($user) {
            if (!$this->store->query('SELECT 1 FROM users WHERE id=? AND is_active=TRUE'.$this->store->lockClause(),[$user])->fetchColumn()) {
                return null;
            }
            $id = $this->knownPlayer($user);
            if (!$id) {
                $id = bin2hex(random_bytes(32));
                $this->store->query('INSERT INTO lanparty_home_players (user_id,player_id) VALUES (?,?)',[$user,$id]);
            }
            return $id;
        });
    }

    /** Read only. Safe inside a dispatcher transaction. */
    public function user(string $player): ?int
    {
        $id = $this->store->query('SELECT h.user_id FROM lanparty_home_players h JOIN users u ON u.id=h.user_id
            WHERE h.player_id=? AND u.is_active=TRUE',[$player])->fetchColumn();
        return $id ? (int) $id : null;
    }

    public function contacts(int $user): array
    {
        return $this->store->query('SELECT f.* FROM lanparty_friends f JOIN lanparty_peers p
            ON f.peer=p.peer AND f.generation=p.generation WHERE f.user_id=? AND p.approved=1 AND p.revoked=0
            AND (f.local_yes=1 OR f.remote_yes=1 OR f.blocked=1) ORDER BY f.peer,f.player',[$user])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function find(string $peer, int $user, string $player): ?array
    {
        return $this->store->query('SELECT f.*,h.player_id FROM lanparty_friends f JOIN lanparty_home_players h ON h.user_id=f.user_id
            JOIN users u ON u.id=f.user_id WHERE f.peer=? AND f.user_id=? AND f.player=? AND f.generation=? AND u.is_active=TRUE',
            [$peer,$user,$player,$this->directory->generation($peer)])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function ensure(string $peer, int $user, string $player, string $generation): array
    {
        $row = $this->find($peer,$user,$player);
        if (!$row) {
            $this->store->query('DELETE FROM lanparty_friends WHERE peer=? AND user_id=? AND player=? AND blocked=0',[$peer,$user,$player]);
            $this->store->query('UPDATE lanparty_friends SET generation=?,local_rev=0,remote_rev=0
                WHERE peer=? AND user_id=? AND player=? AND blocked=1',[$generation,$peer,$user,$player]);
            if (!$this->find($peer,$user,$player)) {
                $this->store->query('INSERT INTO lanparty_friends (peer,user_id,player,generation) VALUES (?,?,?,?)',
                    [$peer,$user,$player,$generation]);
            }
            $row = $this->find($peer,$user,$player);
        }
        return $row;
    }

    public function request(string $peer, int $user, string $player): bool
    {
        return $this->change($peer,$user,$player,'request');
    }

    public function accept(string $peer, int $user, string $player): bool
    {
        return $this->change($peer,$user,$player,'accept');
    }

    public function remove(string $peer, int $user, string $player, bool $block = false): bool
    {
        return $this->change($peer,$user,$player,$block ? 'block' : 'remove');
    }

    public function unblock(string $peer, int $user, string $player): bool
    {
        return (bool) $this->store->query('UPDATE lanparty_friends SET blocked=0
            WHERE user_id=? AND peer=? AND player=? AND blocked=1',[$user,$peer,$player])->rowCount();
    }

    private function revoke(string $peer, int $user, string $player): void
    {
        $key = [$peer,$user,$player];
        $this->store->query('UPDATE lanparty_friends SET local_yes=0,remote_yes=0
            WHERE peer=? AND user_id=? AND player=?',$key);
        $this->store->query("DELETE FROM lanparty_outbox WHERE peer=? AND operation='invite.send'
            AND operation_id IN (SELECT invite_id FROM lanparty_invites WHERE peer=? AND user_id=? AND player=?
            AND outgoing=1 AND state='pending')",[$peer,...$key]);
        $this->store->query("UPDATE lanparty_invites SET state='cancelled' WHERE peer=? AND user_id=? AND player=?
            AND state='pending'",$key);
    }

    private function change(string $peer, int $user, string $player, string $action): bool
    {
        if (!self::valid($player) || !$this->player($user)) {
            return false;
        }
        return $this->store->transaction(function () use ($peer,$user,$player,$action) {
            $pair = $this->store->lockPeer($peer);
            if (!$pair || !$pair['approved'] || $pair['revoked']) {
                return false;
            }
            $row = $this->ensure($peer,$user,$player,$pair['generation']);
            $yes = in_array($action,['request','accept'],true);
            if ($row['blocked'] || ($yes && $row['local_yes']) || ($action === 'accept' && !$row['remote_yes'])) {
                return false;
            }
            $revision = $row['local_rev'] + 1;
            if (!$yes) {
                $this->revoke($peer,$user,$player);
            }
            $this->store->query('UPDATE lanparty_friends SET local_rev=?,local_yes=?,blocked=? WHERE peer=? AND user_id=? AND player=?',
                [$revision,(int) $yes,(int) ($action === 'block'),$peer,$user,$player]);
            $payload = ['from'=>$row['player_id'],'to'=>$player,'revision'=>$revision,'seen'=>(int) $row['remote_rev']];
            (new PeerOutbox($this->store))->enqueue($peer,$pair['generation'],'friend.'.$action,$payload,
                bin2hex(random_bytes(16)), $this->clock ? ($this->clock)() : time());
            return true;
        });
    }

    public static function valid(mixed $player): bool
    {
        return is_string($player) && preg_match('/^[a-f0-9]{64}$/D',$player);
    }

    public function register(PeerDispatcher $dispatcher): void
    {
        foreach (['request','accept','remove','block'] as $action) {
            $dispatcher->register('friend.'.$action, static fn ($peer,$p) =>
                self::valid($p['from'] ?? null) && self::valid($p['to'] ?? null)
                && is_int($p['revision'] ?? null) && $p['revision'] > 0 && is_int($p['seen'] ?? null) && $p['seen'] >= 0,
                function ($peer,$p) use ($action) {
                    $user = $this->user($p['to']);
                    if ($user) {
                        $row = $this->ensure($peer,$user,$p['from'],$this->directory->generation($peer));
                        if (!$row['blocked'] && $p['revision'] > $row['remote_rev']
                            && ($action !== 'accept' || ($row['local_yes'] && $p['seen'] === (int) $row['local_rev']))) {
                            $yes = in_array($action,['request','accept'],true);
                            // A fresh request can overtake an earlier removal in the outbox.
                            if (!$yes || ($action === 'request' && $row['remote_yes'])) {
                                $this->revoke($peer,$user,$p['from']);
                            }
                            $this->store->query('UPDATE lanparty_friends SET remote_rev=?,remote_yes=?
                                WHERE peer=? AND user_id=? AND player=?',[$p['revision'],(int) $yes,$peer,$user,$p['from']]);
                        }
                    }
                    return ['ok'=>true];
                });
        }
    }
}
