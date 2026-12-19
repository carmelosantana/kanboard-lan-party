<?php
namespace Kanboard\Plugin\LanParty\Model;

use Closure;
use Kanboard\Auth\ApiAccessTokenAuth;
use Kanboard\Core\Security\OAuthAuthenticationProviderInterface;
use Kanboard\Core\Security\PasswordAuthenticationProviderInterface;
use Kanboard\Core\Security\PreAuthenticationProviderInterface;
use Kanboard\Event\AuthSuccessEvent;
use PDO;

final class IdentityLink
{
    public function __construct(
        private readonly PeerStore $store,
        private readonly PeerDirectory $directory,
        private readonly ?Closure $clock = null,
    ) {
    }

    public static function onSignIn($container, ?AuthSuccessEvent $event = null): void
    {
        if ($event !== null) {
            session_remove('lanparty_identity_auth');
            try {
                $provider = $container['authenticationManager']->getProvider($event->getAuthType());
            } catch (\LogicException) {
                return;
            }
            if ($provider instanceof PreAuthenticationProviderInterface || $provider instanceof ApiAccessTokenAuth
                || !($provider instanceof PasswordAuthenticationProviderInterface || $provider instanceof OAuthAuthenticationProviderInterface)) {
                return;
            }
        }
        session_set('lanparty_identity_auth', [
            'id'=>$container['userSession']->getId(), 'at'=>time(), 'session'=>bin2hex(random_bytes(32)),
        ]);
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    private static function linkId(string $home, string $visitor, string $code): string
    {
        return hash('sha256', $home."\n".$visitor."\n".$code);
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-f0-9]{64}$/D', $id);
    }

    private static function validName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && strlen($name) <= 255 && !preg_match('/[\x00-\x1f]/', $name);
    }

    private function username(int $user): ?string
    {
        $name = $this->store->query('SELECT username FROM users WHERE id=? AND is_active', [$user])->fetchColumn();
        return self::validName($name) ? $name : null;
    }

    private function locked(string $peer, Closure $write): mixed
    {
        return $this->store->transaction(function () use ($peer, $write) {
            $row = $this->store->lockPeer($peer);
            return $row && $row['approved'] && !$row['revoked'] ? $write($row['generation']) : null;
        });
    }

    private function lookup(string $peer, string $condition, array $params): ?array
    {
        return $this->store->query("SELECT l.user_id,l.peer,l.generation,l.home,l.player_id,l.link_id,l.remote_name
            FROM lanparty_links l JOIN users u ON u.id=l.user_id
            JOIN lanparty_peers p ON p.peer=l.peer AND p.generation=l.generation
            WHERE l.peer=? AND l.state='active' AND u.is_active AND p.approved=1 AND p.revoked=0 AND $condition",
            [$peer, ...$params])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function active(string $peer, int $user): ?array
    {
        return $this->lookup($peer, 'l.user_id=?', [$user]);
    }

    public function byLink(string $peer, string $id): ?array
    {
        return self::validId($id) ? $this->lookup($peer, 'l.link_id=?', [$id]) : null;
    }

    /** Safe inside dispatcher callbacks. The service separately checks its game and protocol. */
    public function granted(string $peer, int $user, string $id, string $service, string $game): ?array
    {
        return $this->lookup($peer, 'l.user_id=? AND l.link_id=? AND EXISTS
            (SELECT 1 FROM lanparty_grants g WHERE g.link_id=l.link_id AND g.service=? AND g.game_id=?)',
            [$user,$id,$service,$game]);
    }

    public function setGrant(string $peer, int $user, string $id, string $service, string $game, bool $allow): bool
    {
        if (!preg_match('/^[a-z][a-z0-9._-]{0,31}$/D', $service) || strlen($game) > 512 || trim($game) !== $game) {
            return false;
        }
        return (bool) $this->locked($peer, function () use ($peer, $user, $id, $service, $game, $allow) {
            if (($this->active($peer, $user)['link_id'] ?? null) !== $id) {
                return false;
            }
            $key = [$id,$service,$game];
            $this->store->query('DELETE FROM lanparty_grants WHERE link_id=? AND service=? AND game_id=?', $key);
            if ($allow) {
                $this->store->query('INSERT INTO lanparty_grants (link_id,service,game_id) VALUES (?,?,?)', $key);
            }
            return true;
        });
    }

    public function pending(string $peer, array $auth): ?array
    {
        return $this->store->query("SELECT link_id,home,local_name,remote_name,state FROM lanparty_links
            WHERE peer=? AND generation=? AND user_id=? AND session_hash=? AND local_name=? AND expires_at>?
            AND state IN ('offered','claimed','approved')", [$peer, $this->directory->generation($peer),
                $auth['id'], hash('sha256', $auth['session']), $this->username($auth['id']), $this->now()])
            ->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function fresh(string $peer, array $auth): bool
    {
        if (!is_int($auth['at'] ?? null) || $auth['at'] <= 0 || $auth['at'] > $this->now() || $auth['session'] === '') {
            return false;
        }
        return !$this->store->query("SELECT 1 FROM lanparty_links
            WHERE peer=? AND user_id=? AND state IN ('active','revoked') AND (changed_at>=? OR session_hash=?)",
            [$peer,$auth['id'],$auth['at'],hash('sha256', $auth['session'])])->fetchColumn();
    }

    private function prepare(string $peer, string $generation, array $auth, string $id, string $home, ?string $remote): ?array
    {
        $name = $this->username($auth['id']);
        if (!$name || !$this->fresh($peer, $auth)) {
            return null;
        }
        $this->discardPending($peer, $generation, $auth['id']);
        // Until activation, retain the sign-in time so a delayed unlink can invalidate older proofs.
        $this->store->query('INSERT INTO lanparty_links
            (peer,generation,link_id,user_id,home,local_name,remote_name,session_hash,expires_at,state,changed_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$peer, $generation, $id, $auth['id'], $home, $name, $remote,
                hash('sha256', $auth['session']), $this->now()+300, $remote === null ? 'offered' : 'claimed', $auth['at']]);
        return $this->pending($peer, $auth);
    }

    /** The code is shown once on the home host and entered on the visiting host. */
    public function begin(string $peer, array $auth): ?array
    {
        return $this->locked($peer, function ($generation) use ($peer, $auth) {
            $code = bin2hex(random_bytes(16));
            $home = $this->directory->origin;
            $row = $this->prepare($peer, $generation, $auth, self::linkId($home, $peer, $code), $home, null);
            return $row ? ['code'=>$code] + $row : null;
        });
    }

    public function claim(string $peer, array $auth, string $code): ?array
    {
        $generation = $this->directory->generation($peer);
        $name = $this->username($auth['id']);
        if (!$generation || !$name || !$this->fresh($peer, $auth) || !preg_match('/^[a-f0-9]{32}$/D', $code)) {
            return null;
        }
        $id = self::linkId($peer, $this->directory->origin, $code);
        $reply = $this->directory->request($peer, 'link.begin', ['code'=>$code, 'username'=>$name],
            hash('sha256', $id.':'.$auth['id'].':'.$auth['session']));
        if (!self::validName($reply['username'] ?? null)) {
            return null;
        }
        return $this->locked($peer, function ($current) use ($peer, $auth, $generation, $name, $id, $reply) {
            if ($current !== $generation || $name !== $this->username($auth['id'])) {
                return null;
            }
            if ($this->store->query('SELECT 1 FROM lanparty_links WHERE peer=? AND link_id=?', [$peer,$id])->fetchColumn()) {
                $pending = $this->pending($peer, $auth);
                return ($pending['link_id'] ?? null) === $id ? $pending : null;
            }
            return $this->prepare($peer, $current, $auth, $id, $peer, $reply['username']);
        });
    }

    public function confirm(string $peer, array $auth, string $id): bool
    {
        $attempt = $this->locked($peer, function ($generation) use ($peer, $auth, $id) {
            $pending = $this->pending($peer, $auth);
            if (!$pending || $pending['link_id'] !== $id || $pending['state'] !== 'claimed') {
                return null;
            }
            if ($pending['home'] !== $peer) {
                $this->store->query("UPDATE lanparty_links SET state='approved' WHERE peer=? AND link_id=?", [$peer,$id]);
                return true;
            }
            // Schedule compensation before the remote commit. Retries keep the original deadline.
            $expiry = $this->store->query('SELECT expires_at FROM lanparty_links WHERE link_id=?', [$id])->fetchColumn();
            $this->notify($peer, $generation, $id, dueAt: $expiry);
            return [$pending, $generation, $expiry];
        });
        if (!is_array($attempt)) {
            return $attempt === true;
        }
        [$row, $generation, $expiry] = $attempt;
        // Never hold a local database lock while calling the other host.
        $reply = $this->directory->request($peer, 'link.confirm', ['link_id'=>$id], $id);
        return (bool) $this->locked($peer, function ($current) use ($peer, $auth, $row, $id, $reply, $generation, $expiry) {
            if ($current !== $generation) {
                return false;
            }
            if ($this->pending($peer, $auth) !== $row) {
                $this->abandonConfirmation($peer, $generation, $id);
                return false;
            }
            if (!self::validId($reply['player_id'] ?? null)) {
                return false;
            }
            // If delivery took the lease first, the peer may already have revoked the link.
            if (!$this->clearNotification($peer, $generation, $id, $expiry)) {
                $this->abandonConfirmation($peer, $generation, $id);
                return false;
            }
            $this->activate($peer, $id, $reply['player_id'], $auth['id']);
            return true;
        });
    }

    public function cancel(string $peer, array $auth, string $id): bool
    {
        return (bool) $this->locked($peer, function ($generation) use ($peer, $auth, $id) {
            if (($this->pending($peer, $auth)['link_id'] ?? null) !== $id) {
                return false;
            }
            $this->discardPending($peer, $generation, $auth['id']);
            return true;
        });
    }

    /** Reconcile abandoned visitor claims even when the original session is gone. */
    public function expireClaims(int $user): void
    {
        $claims = $this->store->query("SELECT peer,generation,link_id FROM lanparty_links
            WHERE user_id=? AND state='claimed' AND home=peer AND (expires_at<=? OR local_name<>?)",
            [$user,$this->now(),$this->username($user) ?? ''])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($claims as $claim) {
            $this->locked($claim['peer'], function ($generation) use ($claim) {
                if ($generation === $claim['generation']) {
                    $this->abandonConfirmation($claim['peer'], $generation, $claim['link_id']);
                }
            });
        }
    }

    private static function revokeId(string $id): string
    {
        return hash('sha256', 'link.revoke:'.$id);
    }

    private function abandonConfirmation(string $peer, string $generation, string $id): void
    {
        $this->store->query("DELETE FROM lanparty_links WHERE peer=? AND generation=? AND link_id=? AND state='claimed' AND home=peer",
            [$peer,$generation,$id]);
        // A competing successful tab has already removed the scheduled revoke.
        $this->store->query("UPDATE lanparty_outbox SET due_at=? WHERE peer=? AND generation=? AND operation_id=? AND operation='link.revoke'",
            [$this->now(),$peer,$generation,self::revokeId($id)]);
    }

    private function clearNotification(string $peer, string $generation, string $id, ?int $dueAt = null): bool
    {
        $sql = "DELETE FROM lanparty_outbox WHERE peer=? AND generation=? AND operation_id=? AND operation='link.revoke'";
        $params = [$peer,$generation,self::revokeId($id)];
        if ($dueAt !== null) {
            $sql .= ' AND due_at=?';
            $params[] = $dueAt;
        }
        return $this->store->query($sql, $params)->rowCount() === 1;
    }

    private function notify(string $peer, string $generation, string $id, ?int $revokedAt = null, ?int $dueAt = null): void
    {
        $this->clearNotification($peer, $generation, $id);
        $payload = ['link_id'=>$id];
        if ($revokedAt !== null) {
            $payload['revoked_at'] = $revokedAt;
        }
        (new PeerOutbox($this->store))->enqueue($peer, $generation, 'link.revoke', $payload,
            self::revokeId($id), $dueAt ?? $this->now());
    }

    private function discardPending(string $peer, string $generation, int $user, ?int $cutoff = null): void
    {
        $where = " WHERE peer=? AND user_id=? AND state IN ('offered','claimed','approved')";
        $pending = $this->store->query('SELECT * FROM lanparty_links'.$where, [$peer,$user])->fetch(PDO::FETCH_ASSOC);
        if ($pending && ($cutoff === null || $pending['changed_at'] <= $cutoff)) {
            $this->store->query('DELETE FROM lanparty_links WHERE link_id=?', [$pending['link_id']]);
            if ($pending['generation'] === $generation && $pending['state'] !== 'offered') {
                $this->notify($peer, $generation, $pending['link_id']);
            }
        }
    }

    public function unlink(string $peer, int $user, string $id): bool
    {
        return (bool) $this->locked($peer, function ($generation) use ($peer, $user, $id) {
            if (($this->active($peer, $user)['link_id'] ?? null) !== $id) {
                return false;
            }
            $now = $this->now();
            $this->revoke($peer, $id, $generation, $now);
            $this->notify($peer, $generation, $id, $now);
            return true;
        });
    }

    private function revoke(string $peer, string $id, string $generation, ?int $revokedAt): void
    {
        $this->store->query("DELETE FROM lanparty_links WHERE peer=? AND generation=? AND link_id=?
            AND state IN ('offered','claimed','approved')", [$peer,$generation,$id]);
        // Delivery can lag a newer sign-in. Never move the cutoff before activation or into the future.
        $cutoff = min($revokedAt ?? 0, $this->now());
        $changed = $this->store->query("UPDATE lanparty_links SET state='revoked',
            changed_at=CASE WHEN changed_at<? THEN ? ELSE changed_at END
            WHERE peer=? AND generation=? AND link_id=? AND state='active'", [$cutoff,$cutoff,$peer,$generation,$id]);
        if (!$changed->rowCount()) {
            return;
        }
        if ($revokedAt !== null) {
            $user = $this->store->query('SELECT user_id FROM lanparty_links WHERE link_id=?', [$id])->fetchColumn();
            $this->discardPending($peer, $generation, $user, $cutoff);
        }
        $this->store->query('DELETE FROM lanparty_grants WHERE link_id=?', [$id]);
    }

    private function activate(string $peer, string $id, string $player, int $user): void
    {
        // A fresh pair of sign-ins can replace a link whose cancellation is still in flight.
        $old = $this->active($peer, $user);
        if ($old) {
            $this->revoke($peer, $old['link_id'], $old['generation'], null);
            $this->notify($peer, $old['generation'], $old['link_id']);
        }
        $this->store->query("UPDATE lanparty_links SET state='active', player_id=?, changed_at=? WHERE peer=? AND link_id=?",
            [$player, $this->now(), $peer, $id]);
    }

    private function homeRequest(string $peer, string $id): ?array
    {
        $row = $this->store->query('SELECT * FROM lanparty_links WHERE peer=? AND generation=? AND link_id=? AND home=? AND expires_at>?',
            [$peer, $this->directory->generation($peer), $id, $this->directory->origin, $this->now()])->fetch(PDO::FETCH_ASSOC);
        return $row && $row['local_name'] === $this->username($row['user_id']) ? $row : null;
    }

    private function homePlayer(int $user): string
    {
        $id = $this->store->query('SELECT player_id FROM lanparty_home_players WHERE user_id=?', [$user])->fetchColumn();
        if (!$id) {
            $id = bin2hex(random_bytes(32));
            $this->store->query('INSERT INTO lanparty_home_players (user_id,player_id) VALUES (?,?)', [$user, $id]);
        }
        return $id;
    }

    /** Dispatcher already holds the peer lock. Authorizers also run before replaying receipts. */
    public function register(PeerDispatcher $dispatcher): void
    {
        $dispatcher->register('link.revoke',
            fn ($peer, $p) => self::validId($p['link_id'] ?? null) && (count($p) === 1
                || (count($p) === 2 && is_int($p['revoked_at'] ?? null) && $p['revoked_at'] > 0)),
            function ($peer, $p) {
                $this->revoke($peer, $p['link_id'], $this->directory->generation($peer), $p['revoked_at'] ?? null);
                return ['ok'=>true];
            });
        $offer = fn ($peer, $p) => $this->homeRequest($peer, self::linkId($this->directory->origin, $peer, $p['code']));
        $dispatcher->register('link.begin', function ($peer, $p) use ($offer) {
            return count($p) === 2 && is_string($p['code'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $p['code'])
                && self::validName($p['username'] ?? null) && in_array($offer($peer, $p)['state'] ?? '', ['offered','claimed'], true);
        }, function ($peer, $p) use ($offer) {
            $row = $offer($peer, $p);
            if (!$row || $row['state'] !== 'offered') {
                return ['error'=>'forbidden'];
            }
            $this->store->query("UPDATE lanparty_links SET state='claimed',remote_name=? WHERE peer=? AND link_id=?",
                [$p['username'],$peer,$row['link_id']]);
            return ['ok'=>true, 'username'=>$row['local_name']];
        });
        $dispatcher->register('link.confirm', function ($peer, $p) {
            return count($p) === 1 && self::validId($p['link_id'] ?? null)
                && in_array($this->homeRequest($peer, $p['link_id'])['state'] ?? '', ['approved','active'], true);
        }, function ($peer, $p) {
            $row = $this->homeRequest($peer, $p['link_id']);
            if (!$row || $row['state'] !== 'approved') {
                return ['error'=>'forbidden'];
            }
            $player = $this->homePlayer($row['user_id']);
            $this->activate($peer, $p['link_id'], $player, $row['user_id']);
            return ['ok'=>true, 'player_id'=>$player];
        });
    }
}
