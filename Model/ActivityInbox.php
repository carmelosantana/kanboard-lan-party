<?php
namespace Kanboard\Plugin\LanParty\Model;

use Closure;
use PDO;

final class ActivityInbox
{
    public function __construct(
        private readonly PeerStore $store,
        private readonly PeerDirectory $directory,
        private readonly Friendship $friends,
        private readonly RoomAvailability $rooms,
        private readonly Closure $game,
        private readonly ?Closure $hidden = null,
        private readonly ?Closure $clock = null,
    ) {
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    public function preferences(int $user): array
    {
        return $this->store->query('SELECT * FROM lanparty_activity WHERE user_id=?',[$user])->fetch(PDO::FETCH_ASSOC)
            ?: ['enabled'=>0,'hidden'=>0,'expires_at'=>0];
    }

    public function settings(int $user, bool $enabled, bool $hidden): void
    {
        $this->store->transaction(function () use ($user,$enabled,$hidden) {
            $this->store->query('SELECT id FROM users WHERE id=?'.$this->store->lockClause(),[$user]);
            $this->store->query('DELETE FROM lanparty_activity WHERE user_id=?',[$user]);
            $this->store->query('INSERT INTO lanparty_activity (user_id,enabled,hidden) VALUES (?,?,?)',
                [$user,(int) $enabled,(int) $hidden]);
        });
    }

    private function visible(int $user, array $row): bool
    {
        return $row['enabled'] && !$row['hidden'] && (!$this->hidden || !($this->hidden)($user));
    }

    public function refresh(int $user, string $slug, ?string $room = null, ?string $protocol = null): bool
    {
        if (!$this->visible($user,$this->preferences($user)) || !($this->game)($slug)
            || ($room !== null && !self::reference($room)) || ($protocol !== null && strlen($protocol)>64)) {
            return false;
        }
        $this->store->query('UPDATE lanparty_activity SET slug=?,room=?,protocol=?,expires_at=?
            WHERE user_id=? AND enabled=1 AND hidden=0',[$slug,$room,$protocol,$this->now()+60,$user]);
        return true;
    }

    private static function reference(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$id);
    }

    private function publish(string $peer, int $user, string $player): array
    {
        $row = $this->preferences($user);
        $ttl = $row['expires_at'] - $this->now();
        $mapping = $this->directory->mappings($peer)[$row['slug'] ?? ''] ?? null;
        if (!$mapping || $ttl <= 0 || !$this->visible($user,$row)) {
            return ['ok'=>true];
        }
        $activity = ['game_id'=>$mapping['game_id'],'status'=>'playing'];
        if ($row['room'] !== null && in_array($row['protocol'],$mapping['protocols'],true)
            && $this->rooms->joinable($peer,$user,$player,$row['room'],$mapping['game_id'],$row['protocol'])) {
            $activity['status'] = 'joinable';
            $activity += ['room'=>$row['room'],'protocol'=>$row['protocol']];
        }
        return ['ok'=>true,'activity'=>$activity,'ttl'=>$ttl];
    }

    private function address(string $peer, int $user, string $player): ?array
    {
        $generation = $this->friends->generation($peer,$user,$player);
        if (!$generation) {
            return null;
        }
        $from = $this->friends->knownPlayer($user);
        return $from ? ['from'=>$from,'to'=>$player,'friendship'=>$generation] : null;
    }

    private function recipient(string $peer, array $p): ?int
    {
        if (!Friendship::valid($p['from'] ?? null) || !Friendship::valid($p['to'] ?? null)
            || !Friendship::valid($p['friendship'] ?? null)) {
            return null;
        }
        $user = $this->friends->user($p['to']);
        return $user && $this->friends->generation($peer,$user,$p['from']) === $p['friendship'] ? $user : null;
    }

    public function presence(string $peer, int $user, string $player, ?int &$ttl = null): ?array
    {
        $address = $this->address($peer,$user,$player);
        if (!$address) {
            return null;
        }
        $start = $this->now();
        $reply = $this->directory->request($peer,'presence.read',$address);
        $p = $reply['activity'] ?? [];
        $ttl = is_int($reply['ttl'] ?? null) ? min(60,$reply['ttl']) - ($this->now()-$start) : 0;
        if ($ttl <= 0 || !is_string($p['game_id'] ?? null)
            || $this->friends->generation($peer,$user,$player) !== $address['friendship']) {
            return null;
        }
        foreach ($this->directory->mappings($peer) as $slug=>$mapping) {
            if ($mapping['game_id'] === $p['game_id']) {
                if (($p['status'] ?? null) === 'joinable' && self::reference($p['room'] ?? null)
                    && in_array($p['protocol'] ?? null,$mapping['protocols'],true)
                    && $this->compatible($peer,$slug,$p)) {
                    return ['game_id'=>$p['game_id'],'status'=>'joinable','room'=>$p['room'],'protocol'=>$p['protocol']];
                }
                return ['game_id'=>$p['game_id'],'status'=>'playing'];
            }
        }
        return null;
    }

    private function compatible(string $peer, string $slug, array $offer): bool
    {
        $adapter = $this->rooms->compatible($peer,$slug);
        return $adapter && $adapter['game_id'] === $offer['game_id'] && $adapter['protocol'] === $offer['protocol'];
    }

    public function challengeProtocols(string $peer, string $slug, array $protocols): array
    {
        $game = $this->rooms->compatible($peer,$slug);
        $playable = preg_grep('~^(save|score)/~',$protocols,PREG_GREP_INVERT);
        return array_values($game ? array_intersect($playable,[$game['protocol']]) : $playable);
    }

    /** Only a trusted local game may declare deterministic seed handling. */
    private function validOffer(string $peer, array $offer): bool
    {
        if (!is_string($offer['game_id'] ?? null) || !is_string($offer['protocol'] ?? null)) {
            return false;
        }
        $slug = $this->directory->resolve($peer,$offer['game_id'],$offer['protocol']);
        if (!$slug) {
            return false;
        }
        if (isset($offer['room'])) {
            return count($offer) === 3 && self::reference($offer['room']) && $this->compatible($peer,$slug,$offer);
        }
        $rules = ($this->game)($slug)['scoring'] ?? [];
        return count($offer) === 7 && $this->challengeProtocols($peer,$slug,[$offer['protocol']]) && ($rules['deterministic'] ?? false) === true
            && is_string($offer['ruleset'] ?? null) && $offer['ruleset'] !== ''
            && $offer['ruleset'] === ($rules['ruleset'] ?? null)
            && is_string($offer['mode'] ?? null)
            && in_array($offer['mode'],array_column($rules['modes'] ?? [],'id') ?: [''],true)
            && is_string($offer['level'] ?? null) && $offer['level'] !== '' && preg_match(ScoreModel::LEVEL_RE,$offer['level'])
            && is_string($offer['seed'] ?? null) && $offer['seed'] !== '' && preg_match(ScoreModel::SEED_RE,$offer['seed'])
            && is_int($offer['deadline'] ?? null) && $offer['deadline'] > $this->now();
    }

    private function available(string $peer, int $user, string $player, array $offer): bool
    {
        return $this->validOffer($peer,$offer) && (!isset($offer['room'])
            || $this->rooms->joinable($peer,$user,$player,$offer['room'],$offer['game_id'],$offer['protocol'],true));
    }

    /** Queue only a reference. The recipient must fetch the live offer from its authority. */
    public function send(string $peer, int $user, string $player, array $offer): ?string
    {
        $address = $this->address($peer,$user,$player);
        if (!$address) {
            return null;
        }
        return $this->store->transaction(function () use ($peer,$user,$player,$address,$offer) {
            $pair = $this->store->lockPeer($peer);
            if ($this->friends->generation($peer,$user,$player) !== $address['friendship']
                || !$this->available($peer,$user,$player,$offer)) {
                return null;
            }
            $id = bin2hex(random_bytes(32));
            $this->store->query("INSERT INTO lanparty_invites
                (invite_id,user_id,peer,player,friendship,outgoing,offer,room,deadline,state) VALUES (?,?,?,?,?,1,?,?,?,'pending')",
                [$id,$user,$peer,$player,$address['friendship'],json_encode($offer,JSON_THROW_ON_ERROR),
                    $offer['room'] ?? null,$offer['deadline'] ?? null]);
            (new PeerOutbox($this->store))->enqueue($peer,$pair['generation'],'invite.send',
                $address+['id'=>$id,'deadline'=>$offer['deadline'] ?? null],$id,$this->now());
            return $id;
        });
    }

    private function outgoing(string $peer, array $p): ?array
    {
        $user = $this->recipient($peer,$p);
        // A lost answer acknowledgment can leave the recipient pending. It may re-read the
        // same offer and replay its operation ID, but finish() only transitions pending rows.
        $json = $this->store->query("SELECT offer FROM lanparty_invites WHERE invite_id=? AND user_id=? AND peer=?
            AND player=? AND friendship=? AND outgoing=1 AND state IN ('pending','accepted','declined')",
            [$p['id'],$user,$peer,$p['from'],$p['friendship']])->fetchColumn();
        if (!$json) {
            return null;
        }
        $offer = json_decode($json,true,16,JSON_THROW_ON_ERROR);
        return $this->available($peer,$user,$p['from'],$offer) ? $offer : null;
    }

    private function entry(array $row): ?array
    {
        $peer = $row['peer'];
        $player = $row['player'];
        $user = (int) $row['user_id'];
        $address = $this->address($peer,$user,$player);
        if (!$address || $address['friendship'] !== $row['friendship']) {
            return null;
        }
        $payload = $address+['id'=>$row['invite_id']];
        if ($row['outgoing']) {
            $offer = json_decode($row['offer'],true,16,JSON_THROW_ON_ERROR);
            if (!$this->available($peer,$user,$player,$offer)) {
                return null;
            }
        } else {
            $offer = $this->directory->request($peer,'invite.read',$payload)['offer'] ?? null;
            if (!is_array($offer) || !$this->validOffer($peer,$offer)
                || $this->friends->generation($peer,$user,$player) !== $row['friendship']) {
                return null;
            }
        }
        return compact('peer','player','offer','payload') + ['outgoing'=>(bool) $row['outgoing']];
    }

    public function pending(int $user): array
    {
        $rows = $this->store->query("SELECT * FROM lanparty_invites WHERE user_id=? AND state='pending'
            AND (deadline IS NULL OR deadline>?)",[$user,$this->now()])->fetchAll(PDO::FETCH_ASSOC);
        $entries = [];
        foreach ($rows as $row) {
            $item = $this->entry($row);
            if ($item) {
                $entries[$row['invite_id']] = $item;
            }
        }
        return $entries;
    }

    public function answer(int $user, string $id, bool $accept): ?array
    {
        $row = $this->store->query("SELECT * FROM lanparty_invites WHERE invite_id=? AND user_id=? AND outgoing=0
            AND state='pending'",[$id,$user])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !($entry = $this->entry($row))) {
            return null;
        }
        $reply = $this->directory->request($row['peer'],'invite.answer',$entry['payload']+['accept'=>$accept],
            hash('sha256',$id.($accept ? 'accept' : 'decline')));
        if (empty($reply['ok']) || !$this->validOffer($row['peer'],$entry['offer'])
            || $this->friends->generation($row['peer'],$user,$row['player']) !== $row['friendship']) {
            return null;
        }
        $saved = $this->store->query("UPDATE lanparty_invites SET state=?,offer=? WHERE invite_id=? AND state='pending'",
            [$accept ? 'accepted' : 'declined',$accept ? json_encode($entry['offer'],JSON_THROW_ON_ERROR) : null,$id]);
        return $saved->rowCount() ? $entry : null;
    }

    public function challenge(int $user, string $slug, string $id): ?array
    {
        $row = $this->store->query("SELECT * FROM lanparty_invites WHERE invite_id=? AND user_id=? AND outgoing=0
            AND state='accepted' AND deadline>?",[$id,$user,$this->now()])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['friendship'] !== $this->friends->generation($row['peer'],$user,$row['player'])) {
            return null;
        }
        $offer = json_decode($row['offer'],true,16,JSON_THROW_ON_ERROR);
        return $this->validOffer($row['peer'],$offer)
            && $this->directory->resolve($row['peer'],$offer['game_id'],$offer['protocol']) === $slug ? $offer : null;
    }

    public function cancel(int $user, string $id): bool
    {
        return $this->store->transaction(fn () => $this->cancelOutgoing($user,$id));
    }

    /** Called inside RoomService::close, which already owns the transaction. */
    public function cancelRoom(string $room): void
    {
        $rows = $this->store->query("SELECT user_id,invite_id FROM lanparty_invites
            WHERE room=? AND outgoing=1 AND state='pending'",[$room])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $this->cancelOutgoing($row['user_id'],$row['invite_id']);
        }
    }

    private function cancelOutgoing(int $user, string $id): bool
    {
        $row = $this->store->query('SELECT i.*,h.player_id FROM lanparty_invites i
            JOIN lanparty_home_players h ON h.user_id=i.user_id WHERE i.user_id=? AND i.invite_id=? AND i.outgoing=1',
            [$user,$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !$this->finish($id,'cancelled')) {
            return false;
        }
        $peer = $row['peer'];
        $this->store->query("DELETE FROM lanparty_outbox WHERE peer=? AND operation_id=? AND operation='invite.send'",[$peer,$id]);
        if ($this->friends->generation($peer,$user,$row['player']) === $row['friendship']) {
            $payload = ['id'=>$id,'from'=>$row['player_id'],'to'=>$row['player'],'friendship'=>$row['friendship']];
            (new PeerOutbox($this->store))->enqueue($peer,$this->directory->generation($peer),'invite.cancel',
                $payload,bin2hex(random_bytes(16)),$this->now());
        }
        return true;
    }

    private function finish(string $id, string $state): bool
    {
        return (bool) $this->store->query("UPDATE lanparty_invites SET state=? WHERE invite_id=? AND state='pending'",
            [$state,$id])->rowCount();
    }

    public function register(PeerDispatcher $dispatcher): void
    {
        $dispatcher->registerRead('presence.read',fn ($peer,$p) => $this->recipient($peer,$p) !== null,
            fn ($peer,$p) => $this->publish($peer,$this->recipient($peer,$p),$p['from']));
        $valid = fn ($peer,$p) => Friendship::valid($p['id'] ?? null) && $this->recipient($peer,$p) !== null;
        $dispatcher->registerRead('invite.read',$valid,
            fn ($peer,$p) => ['ok'=>true,'offer'=>$this->outgoing($peer,$p)]);
        $dispatcher->register('invite.send',$valid,function ($peer,$p) {
            $deadline = $p['deadline'] ?? null;
            if ($deadline !== null && (!is_int($deadline) || $deadline <= $this->now())) {
                return ['ok'=>true];
            }
            if (!$this->store->query('SELECT 1 FROM lanparty_invites WHERE invite_id=?',[$p['id']])->fetchColumn()) {
                $this->store->query("INSERT INTO lanparty_invites (invite_id,user_id,peer,player,friendship,outgoing,deadline,state)
                    VALUES (?,?,?,?,?,0,?,'pending')",[$p['id'],$this->recipient($peer,$p),$peer,$p['from'],$p['friendship'],$deadline]);
            }
            return ['ok'=>true];
        });
        $dispatcher->register('invite.cancel',$valid,function ($peer,$p) {
            $user = $this->recipient($peer,$p);
            // Record a tombstone even if cancellation overtook the original notification.
            if (!$this->store->query('SELECT 1 FROM lanparty_invites WHERE invite_id=?',[$p['id']])->fetchColumn()) {
                $this->store->query("INSERT INTO lanparty_invites (invite_id,user_id,peer,player,friendship,outgoing,state)
                    VALUES (?,?,?,?,?,0,'cancelled')",[$p['id'],$user,$peer,$p['from'],$p['friendship']]);
            } else {
                $this->store->query("UPDATE lanparty_invites SET state='cancelled' WHERE invite_id=? AND user_id=?
                    AND peer=? AND player=? AND friendship=? AND outgoing=0 AND state='pending'",
                    [$p['id'],$user,$peer,$p['from'],$p['friendship']]);
            }
            return ['ok'=>true];
        });
        $dispatcher->register('invite.answer',$valid,function ($peer,$p) {
            if (!is_bool($p['accept'] ?? null) || !$this->outgoing($peer,$p)
                || !$this->finish($p['id'],$p['accept'] ? 'accepted' : 'declined')) {
                return ['error'=>'conflict'];
            }
            return ['ok'=>true];
        });
    }
}
