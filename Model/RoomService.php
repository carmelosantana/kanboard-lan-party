<?php
namespace Kanboard\Plugin\LanParty\Model;

use Closure;
use PDO;

final class RoomService extends RoomAvailability
{
    public function __construct(
        private readonly PeerStore $store,
        private readonly PeerDirectory $directory,
        private readonly Closure $friends,
        private readonly Closure $adapter,
        private readonly ?Closure $clock = null,
        private readonly ?Closure $cancelInvites = null,
    ) {
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    public function create(int $user, string $slug, string $gameId, string $protocol,
        ?string $mode = null, ?int $capacity = null): ?string
    {
        $game = ($this->adapter)($slug);
        $mode ??= $game->mode ?? 'race';
        $capacity ??= $game->capacity ?? 2;
        if (!$game || $game->protocol !== $protocol || ($game->mode !== null && $game->mode !== $mode)
            || ($game->capacity !== null && $game->capacity !== $capacity) || $capacity < 2 || $capacity > 16
            || !preg_match('~^[a-zA-Z0-9_.-]{1,64}$~D',$mode)) {
            return null;
        }
        $id = bin2hex(random_bytes(16));
        $this->store->query('INSERT INTO lanparty_rooms
            (room_id,owner_id,slug,game_id,protocol,mode,capacity,revision,closed) VALUES (?,?,?,?,?,?,?,1,0)',
            [$id,$user,$slug,$gameId,$protocol,$mode,$capacity]);
        return $id;
    }


    public function compatible(string $peer, string $slug): ?array
    {
        $mapping = $this->directory->mappings($peer)[$slug] ?? null;
        $adapter = ($this->adapter)($slug);
        if (!$mapping || !$adapter || $this->directory->resolve($peer,$mapping['game_id'],$adapter->protocol) !== $slug) {
            return null;
        }
        return ['game_id'=>$mapping['game_id'],'protocol'=>$adapter->protocol];
    }

    public function reserve(string $peer, string $player, string $room, string $slug, ?array $retry = null,
        ?bool &$retryable = null): ?array
    {
        $retryable = false;
        $mapping = $this->compatible($peer,$slug);
        if (!$mapping) {
            return null;
        }
        $attempt = $retry['attempt'] ?? bin2hex(random_bytes(16));
        $proof = $retry['proof'] ?? bin2hex(random_bytes(32));
        $payload = $mapping + compact('room','player','attempt') + ['proof_hash'=>hash('sha256',$proof)];
        // Retry the same proof, but request a fresh view of the hold on each exchange.
        $start = $this->now();
        $response = $this->directory->request($peer,'room.join',$payload);
        $retryable = ($response['error'] ?? null) === 'unavailable';
        $ttl = $response['ttl'] ?? null;
        $game = ($this->adapter)($slug);
        if (($response['ok'] ?? null) !== true || !is_int($ttl) || $ttl < 1 || $ttl > 30
            || !$game || $this->compatible($peer,$slug) !== $mapping) {
            return null;
        }
        // Start at local send time so even a slow response cannot extend the hold.
        $expires = $start + $ttl;
        if ($expires <= $this->now()) {
            return null;
        }
        return compact('room','attempt','proof') + ['expires_at'=>$expires,'action'=>$peer.$game->handoffPath];
    }

    public function leave(string $peer, string $player, string $room, string $slug, ?string $attempt = null): bool
    {
        $mapping = $this->compatible($peer,$slug);
        $payload = compact('room','player');
        if ($attempt !== null) {
            $payload['attempt'] = $attempt;
        }
        return $mapping && ($this->directory->request($peer,'room.leave',$mapping+$payload)['ok'] ?? false) === true;
    }

    public function owned(int $user, string $slug): array
    {
        return $this->store->query('SELECT room_id FROM lanparty_rooms WHERE owner_id=? AND slug=? AND closed=0',
            [$user,$slug])->fetchAll(PDO::FETCH_COLUMN);
    }

    public function exit(string $room, string $member): bool
    {
        return $this->store->transaction(function () use ($room,$member) {
            $row = $this->room($room);
            if ($row && $member === 'owner:'.$row['owner_id']) {
                $this->closeLocked($row);
                return true;
            }
            $seat = $row ? ($this->seats($row)[$member] ?? null) : null;
            if (!$seat) {
                return false;
            }
            $this->release($row,$seat);
            return true;
        });
    }

    public function finish(string $room, string $slug, array $result): bool
    {
        return $this->store->transaction(function () use ($room,$slug,$result) {
            $row = $this->room($room);
            if (!$row || $row['slug'] !== $slug) {
                return false;
            }
            $seats = $this->seats($row);
            if (!$seats || in_array('held',array_column($seats,'state'),true)
                || (array_key_exists('attempt',$result) && (!is_string($result['attempt']) || !isset($seats[$result['attempt']])))) {
                return false;
            }
            $game = ($this->adapter)($slug);
            if (!$game || $game->protocol !== $row['protocol']
                || ($game->autoStart && (!$row['started'] || count($seats)+1 !== (int) $row['capacity']))
                || !$this->accepted($game->finish,$row,$result)) {
                return false;
            }
            $this->closeLocked($row);
            return true;
        });
    }

    private function room(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) {
            return null;
        }
        $suffix = $this->store->lockClause();
        if ($suffix === '') {
            $this->store->query('UPDATE lanparty_rooms SET revision=revision WHERE room_id=?',[$id]);
        }
        return $this->store->query('SELECT * FROM lanparty_rooms WHERE room_id=? AND closed=0'.$suffix,[$id])
            ->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function permitted(array $room, string $peer, string $player): bool
    {
        return $this->directory->resolve($peer,$room['game_id'],$room['protocol']) === $room['slug']
            && (($this->adapter)($room['slug'])?->protocol === $room['protocol'])
            && ($this->friends)($peer,(int) $room['owner_id'],$player);
    }

    private function participants(array $room): array
    {
        return $this->store->query("SELECT * FROM lanparty_room_members WHERE room_id=? AND state<>'released'
            ORDER BY attempt".$this->store->lockClause(),[$room['room_id']])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function seats(array &$room): array
    {
        $seats = [];
        foreach ($this->participants($room) as $row) {
            if (($row['state'] === 'held' && $row['expires_at'] <= $this->now())
                || $this->directory->generation($row['peer']) !== $row['generation']
                || !$this->permitted($room,$row['peer'],$row['player_id'])
                || $row['friendship'] !== (string) ($this->friends)($row['peer'],(int) $room['owner_id'],$row['player_id'])) {
                $this->release($room,$row);
                $room['started'] = 0;
                ++$room['revision'];
                continue;
            }
            $seats[$row['attempt']] = $row;
        }
        return $seats;
    }

    public function joinable(string $peer, int $hostUser, string $player, string $room,
        string $gameId, string $protocol, bool $invitation = false): bool
    {
        return $this->atomic(function () use ($peer,$hostUser,$player,$room,$gameId,$protocol) {
            $r = $this->room($room);
            if (!$r || (int) $r['owner_id'] !== $hostUser || $r['game_id'] !== $gameId || $r['protocol'] !== $protocol) {
                return false;
            }
            return count($this->seats($r))+1 < $r['capacity'] && !$r['started'] && $this->permitted($r,$peer,$player);
        });
    }

    private function atomic(Closure $work): mixed
    {
        return $this->store->inTransaction() ? $work() : $this->store->transaction($work);
    }

    public function roster(string $id): ?array
    {
        return $this->atomic(fn () => $this->lockedRoster($id));
    }

    private function lockedRoster(string $id): ?array
    {
        $r = $this->room($id);
        if (!$r) {
            return null;
        }
        $members = ['owner:'.$r['owner_id']];
        foreach ($this->seats($r) as $seat) {
            if ($seat['state'] === 'active') {
                $members[] = $seat['attempt'];
            }
        }
        return ['game'=>$r['slug'],'revision'=>(int) $r['revision'],'members'=>$members];
    }

    private function authorize(string $peer, array $p): bool
    {
        if (!is_string($p['room'] ?? null) || !is_string($p['player'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D',$p['player'])) {
            return false;
        }
        $r = $this->room($p['room']);
        if (!$r || ($p['game_id'] ?? null) !== $r['game_id'] || ($p['protocol'] ?? null) !== $r['protocol']) {
            return false;
        }
        // Reap before the dispatcher's savepoint so denied operations cannot revive seats.
        $this->seats($r);
        return $this->permitted($r,$peer,$p['player']);
    }

    public function register(PeerDispatcher $dispatcher): void
    {
        $auth = fn ($peer,$p) => $this->authorize($peer,$p);
        $attempt = fn ($peer,$p) => $auth($peer,$p) && is_string($p['attempt'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/D',$p['attempt']);
        $dispatcher->registerRead('room.read',$auth,function ($peer,$p) {
            $room = $this->room($p['room']);
            if (!$room) {
                return ['error'=>'forbidden'];
            }
            $occupied = count($this->seats($room))+1;
            return ['ok'=>true,'capacity'=>(int) $room['capacity'],'occupied'=>$occupied,
                'visibility'=>$room['visibility'],'started'=>(bool) $room['started'],
                'mode'=>$room['mode'],'revision'=>(int) $room['revision']];
        });
        $dispatcher->register('room.join',$attempt,fn ($peer,$p) => $this->join($peer,$p));
        $dispatcher->register('room.confirm',$attempt,function ($peer,$p) {
            $room = $this->room($p['room']);
            $seat = $room ? ($this->seats($room)[$p['attempt']] ?? null) : null;
            if (!$seat || $seat['peer'] !== $peer || $seat['player_id'] !== $p['player'] || !is_string($p['proof'] ?? null)) {
                return ['error'=>'forbidden'];
            }
            return ['ok'=>true,'confirmed'=>$this->confirm($room,$seat,$p['proof'])];
        });
        $dispatcher->register('room.leave',$auth,function ($peer,$p) {
            $room = $this->room($p['room']);
            foreach ($room ? $this->seats($room) : [] as $seat) {
                if ($seat['peer'] === $peer && $seat['player_id'] === $p['player']
                    && (!array_key_exists('attempt',$p) || $seat['attempt'] === $p['attempt'])) {
                    $this->release($room,$seat);
                    return ['ok'=>true];
                }
            }
            return ['error'=>'conflict'];
        });
    }

    private function join(string $peer, array $p): array
    {
        $room = $this->room($p['room']);
        if (!$room || !$this->permitted($room,$peer,$p['player']) || !is_string($p['proof_hash'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D',$p['proof_hash'])) {
            return ['error'=>'forbidden'];
        }
        $seats = $this->seats($room);
        if ($room['started']) {
            return ['error'=>'conflict'];
        }
        foreach ($seats as $seat) {
            if ($seat['peer'] === $peer && $seat['player_id'] === $p['player']) {
                return $seat['state'] === 'held' && $seat['attempt'] === $p['attempt'] && $seat['proof_hash'] === $p['proof_hash']
                    ? ['ok'=>true,'ttl'=>max(0,min(30,(int) $seat['expires_at']-$this->now()))] : ['error'=>'conflict'];
            }
        }
        // The owner occupies the first seat. A locked room serializes contenders from different peers.
        if (count($seats)+1 >= $room['capacity'] || $this->store->query(
            'SELECT 1 FROM lanparty_room_members WHERE room_id=? AND attempt=?',[$p['room'],$p['attempt']])->fetchColumn()) {
            return ['error'=>'conflict'];
        }
        $deadline = $this->now()+30;
        $this->store->query("INSERT INTO lanparty_room_members
            (room_id,attempt,peer,generation,player_id,proof_hash,state,expires_at,friendship) VALUES (?,?,?,?,?,?,'held',?,?)",
            [$p['room'],$p['attempt'],$peer,$this->directory->generation($peer),$p['player'],$p['proof_hash'],$deadline,
                (string) ($this->friends)($peer,(int) $room['owner_id'],$p['player'])]);
        return ['ok'=>true,'ttl'=>30];
    }

    public function redeem(string $id, string $slug, string $attempt, string $proof): bool
    {
        return $this->store->transaction(function () use ($id,$slug,$attempt,$proof) {
            $room = $this->room($id);
            if (!$room || $room['slug'] !== $slug) {
                return false;
            }
            $seat = $this->seats($room)[$attempt] ?? null;
            return $seat && $this->confirm($room,$seat,$proof);
        });
    }

    // Keep eligibility cleanup, but discard any partial game writes on a refusal.
    private function accepted(Closure $callback, array $room, array $data): bool
    {
        $this->store->query('SAVEPOINT lanparty_game');
        $ok = $callback($room,$data) === true;
        if (!$ok) {
            $this->store->query('ROLLBACK TO SAVEPOINT lanparty_game');
        }
        $this->store->query('RELEASE SAVEPOINT lanparty_game');
        return $ok;
    }

    private function confirm(array $room, array $seat, string $proof): bool
    {
        if ($seat['state'] !== 'held' || !hash_equals($seat['proof_hash'],hash('sha256',$proof))) {
            return false;
        }
        $game = ($this->adapter)($room['slug']);
        if (!$game || !$this->accepted($game->confirm,$room,$seat)) {
            $this->release($room,$seat);
            return false;
        }
        $this->store->query("UPDATE lanparty_room_members SET state='active',proof_hash='',expires_at=0
            WHERE room_id=? AND attempt=?",[$room['room_id'],$seat['attempt']]);
        $start = $game->autoStart && (int) $this->store->query(
            "SELECT COUNT(*) FROM lanparty_room_members WHERE room_id=? AND state='active'",
            [$room['room_id']])->fetchColumn()+1 === (int) $room['capacity'];
        $this->store->query('UPDATE lanparty_rooms SET revision=revision+1,started=? WHERE room_id=?',
            [(int) $start,$room['room_id']]);
        return true;
    }

    private function release(array $room, array $seat): void
    {
        $this->store->query("UPDATE lanparty_room_members SET state='released',proof_hash=''
            WHERE room_id=? AND attempt=?",[$room['room_id'],$seat['attempt']]);
        $this->store->query('UPDATE lanparty_rooms SET started=0,revision=revision+1 WHERE room_id=?',[$room['room_id']]);
        if ($game = ($this->adapter)($room['slug'])) {
            ($game->release)($room,$seat);
        }
    }

    /** Call while replacing/removing the peer mapping, before it can be restored. */
    public function invalidateMapping(string $peer, string $slug): void
    {
        $this->atomic(function () use ($peer,$slug) {
            foreach ($this->openRooms($slug) as $room) {
                foreach ($this->participants($room) as $seat) {
                    if ($seat['peer'] === $peer) {
                        $this->release($room,$seat);
                    }
                }
            }
        });
    }

    /** Call before unregistering the adapter so it can release its game state. */
    public function disableGame(string $slug): void
    {
        $this->atomic(function () use ($slug) {
            foreach ($this->openRooms($slug) as $room) {
                $this->closeLocked($room);
            }
        });
    }

    private function openRooms(string $slug): array
    {
        if ($this->store->lockClause() === '') {
            $this->store->query('UPDATE lanparty_rooms SET revision=revision WHERE slug=? AND closed=0',[$slug]);
        }
        return $this->store->query('SELECT * FROM lanparty_rooms WHERE slug=? AND closed=0 ORDER BY room_id'
            .$this->store->lockClause(),[$slug])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function close(int $owner, string $id): bool
    {
        return $this->store->transaction(function () use ($owner,$id) {
            $room = $this->room($id);
            if (!$room || (int) $room['owner_id'] !== $owner) {
                return false;
            }
            $this->closeLocked($room);
            return true;
        });
    }

    private function closeLocked(array $room): void
    {
        foreach ($this->participants($room) as $seat) {
            $this->release($room,$seat);
        }
        $this->store->query('UPDATE lanparty_rooms SET closed=1,revision=revision+1 WHERE room_id=?',[$room['room_id']]);
        if ($this->cancelInvites) {
            ($this->cancelInvites)($room['room_id']);
        }
    }
}
