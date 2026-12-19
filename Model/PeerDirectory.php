<?php
namespace Kanboard\Plugin\LanParty\Model;

use Closure;
use InvalidArgumentException;
use PDO;

final class PeerDirectory
{
    public function __construct(
        private readonly PeerStore $store,
        public readonly string $origin,
        private readonly PeerTransport $transport,
        private readonly Closure $games,
        private readonly ?Closure $changed = null,
    ) {
    }

    public function register(PeerDispatcher $dispatcher): void
    {
        $empty = static fn (string $peer, array $payload) => $payload === [];
        $valid = function (string $peer, array $payload, int $now): bool {
            $state = $this->store->peer($peer);
            return $payload === [] && ($state['approved'] || $this->store->query(
                'SELECT 1 FROM lanparty_pairings WHERE peer=? AND generation=? AND expires_at>?',
                [$peer, $state['generation'], $now]
            )->fetchColumn());
        };
        $dispatcher->register('peer.approve', $valid, function ($peer) {
            $this->store->query('UPDATE lanparty_peers SET approved=1 WHERE peer=? AND revoked=0', [$peer]);
            return ['ok'=>true];
        });
        $dispatcher->register('peer.revoke', $empty, function ($peer) {
            $this->disable($peer);
            return ['ok'=>true];
        });
        $dispatcher->registerRead('games.list', $empty, fn ($peer) => [
            'ok'=>true, 'games'=>array_values($this->mappings($peer)),
        ]);
    }

    public function active(): array
    {
        return $this->store->query('SELECT peer FROM lanparty_peers WHERE approved=1 AND revoked=0 ORDER BY peer')
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function generation(string $peer): ?string
    {
        $row = $this->store->peer($peer);
        return $row && $row['approved'] && !$row['revoked'] ? $row['generation'] : null;
    }

    public function approve(string $peer, ?array $invitation, int $now): array
    {
        if (!PeerTransport::validOrigin($peer) || !PeerTransport::validOrigin($this->origin) || $peer === $this->origin) {
            throw new InvalidArgumentException();
        }
        if ($invitation !== null && (($invitation['origin'] ?? null) !== $peer
            || ($invitation['recipient'] ?? null) !== $this->origin
            || !is_int($invitation['expires_at'] ?? null) || $invitation['expires_at'] <= $now
            || $invitation['expires_at'] > $now + 900 || !is_string($invitation['generation'] ?? null)
            || !preg_match('/^[a-f0-9]{48}$/D', $invitation['generation']))) {
            throw new InvalidArgumentException();
        }
        $generation = $invitation['generation'] ?? bin2hex(random_bytes(24));
        $deadline = $invitation['expires_at'] ?? $now + 900;
        $this->store->transaction(function () use ($peer, $generation, $now, $deadline) {
            $old = $this->store->lockPeer($peer);
            if (($old && !$old['revoked']) || $this->store->query(
                'SELECT 1 FROM lanparty_pairings WHERE peer=? AND generation=?', [$peer, $generation]
            )->fetchColumn()) {
                throw new InvalidArgumentException();
            }
            if ($old) {
                $this->store->query('DELETE FROM lanparty_peers WHERE peer=?', [$peer]);
            }
            $this->store->query('INSERT INTO lanparty_pairings (peer,generation,expires_at) VALUES (?,?,?)',
                [$peer, $generation, $deadline]);
            $this->store->enroll($peer, $generation);
            (new PeerOutbox($this->store))->enqueue($peer, $generation, 'peer.approve', [], bin2hex(random_bytes(16)), $now);
        });
        return ['origin'=>$this->origin,'recipient'=>$peer,'generation'=>$generation,'expires_at'=>$deadline];
    }

    private function disable(string $peer): void
    {
        $this->store->query('UPDATE lanparty_peers SET revoked=1, approved=0 WHERE peer=?', [$peer]);
        $this->store->query('DELETE FROM lanparty_peer_games WHERE peer=?', [$peer]);
        if ($this->changed) {
            ($this->changed)($peer, null);
        }
        $this->store->query("DELETE FROM lanparty_outbox WHERE peer=? AND operation<>'peer.revoke'", [$peer]);
    }

    public function revoke(string $peer, int $now): void
    {
        $this->store->transaction(function () use ($peer, $now) {
            $row = $this->store->lockPeer($peer);
            if (!$row || $row['revoked']) {
                return;
            }
            $this->disable($peer);
            (new PeerOutbox($this->store))->enqueue($peer, $row['generation'], 'peer.revoke', [], bin2hex(random_bytes(16)), $now);
        });
    }

    public function request(string $peer, string $op, array $payload, ?string $id = null): array
    {
        $generation = $this->generation($peer);
        if (!$generation) {
            return ['error'=>'forbidden'];
        }
        $reply = $this->transport->exchange([
            'peer'=>$peer, 'operation'=>$op, 'generation'=>$generation, 'operation_id'=>$id ?? bin2hex(random_bytes(16)),
            'payload'=>json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        return $this->generation($peer) === $generation ? $reply : ['error'=>'forbidden'];
    }

    public function discover(string $peer): array
    {
        $reply = $this->request($peer, 'games.list', []);
        $games = [];
        foreach (is_array($reply['games'] ?? null) ? $reply['games'] : [] as $row) {
            if (self::validMapping($row['game_id'] ?? null, $row['protocols'] ?? null)) {
                $games[] = ['game_id'=>$row['game_id'], 'protocols'=>$row['protocols']];
            }
        }
        return $games;
    }

    private static function validMapping(mixed $id, mixed $protocols): bool
    {
        if (!is_string($id) || strlen($id) > 512 || !str_starts_with($id, 'https://')
            || !filter_var($id, FILTER_VALIDATE_URL) || parse_url($id, PHP_URL_USER) !== null
            || parse_url($id, PHP_URL_FRAGMENT) !== null || parse_url($id, PHP_URL_QUERY) !== null
            || !is_array($protocols) || !array_is_list($protocols) || !$protocols || count($protocols) > 32) {
            return false;
        }
        foreach ($protocols as $protocol) {
            if (!is_string($protocol) || !preg_match('~^[a-zA-Z0-9./_-]{1,64}$~D', $protocol)) {
                return false;
            }
        }
        return true;
    }

    public function map(string $peer, string $slug, string $id, array $protocols): void
    {
        if (!isset(($this->games)()[$slug]) || ($id !== '' && !self::validMapping($id, $protocols))) {
            throw new InvalidArgumentException();
        }
        $this->store->transaction(function () use ($peer, $slug, $id, $protocols) {
            $row = $this->store->lockPeer($peer);
            if (!$row || !$row['approved'] || $row['revoked']) {
                throw new InvalidArgumentException();
            }
            $previous = $this->store->query('DELETE FROM lanparty_peer_games WHERE peer=? AND slug=?', [$peer, $slug]);
            if ($id !== '') {
                if ($this->store->query('SELECT 1 FROM lanparty_peer_games WHERE peer=? AND game_id=?', [$peer,$id])->fetchColumn()) {
                    throw new InvalidArgumentException();
                }
                $this->store->query('INSERT INTO lanparty_peer_games (peer,slug,game_id,protocols) VALUES (?,?,?,?)',
                    [$peer,$slug,$id,json_encode($protocols, JSON_THROW_ON_ERROR)]);
            }
            if ($previous->rowCount() && $this->changed) {
                ($this->changed)($peer,$slug);
            }
        });
    }

    public function mappings(string $peer): array
    {
        $enabled = ($this->games)();
        $games = [];
        foreach ($this->store->query('SELECT * FROM lanparty_peer_games WHERE peer=? ORDER BY slug', [$peer]) as $row) {
            if (isset($enabled[$row['slug']])) {
                $games[$row['slug']] = ['game_id'=>$row['game_id'], 'protocols'=>json_decode($row['protocols'], true, 8, JSON_THROW_ON_ERROR)];
            }
        }
        return $games;
    }

    public function resolve(string $peer, string $id, string $protocol): ?string
    {
        if ($this->generation($peer)) {
            foreach ($this->mappings($peer) as $slug => $mapping) {
                if ($mapping['game_id'] === $id && in_array($protocol, $mapping['protocols'], true)) {
                    return $slug;
                }
            }
        }
        return null;
    }
}
