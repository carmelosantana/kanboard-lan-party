<?php
namespace Kanboard\Plugin\LanParty\Model;

use PDO;

final class PeerOutbox
{
    public function __construct(private readonly PeerStore $store)
    {
    }

    public function enqueue(string $peer, string $generation, string $op, array $payload, string $id, int $now): void
    {
        $this->store->query('INSERT INTO lanparty_outbox (peer,generation,operation_id,operation,payload,due_at)
            VALUES (?,?,?,?,?,?)', [$peer, $generation, $id, $op, json_encode($payload, JSON_THROW_ON_ERROR), $now]);
    }

    public function onActivity(PeerTransport $transport, int $now, ?string $operationId = null): void
    {
        try {
            $this->drain([$transport, 'exchange'], $now, 1, $operationId);
        } catch (\Throwable) {
            // The lease expires even if delivery is interrupted. Local play stays available.
        }
    }

    public function drain(callable $send, int $now, int $limit = 2, ?string $operationId = null): void
    {
        $where = ' WHERE peer=? AND generation=? AND operation_id=?';
        $filter = $operationId === null ? '' : ' AND operation_id=?';
        $rows = $this->store->query('SELECT * FROM lanparty_outbox WHERE due_at>=0 AND due_at<=?'.$filter
            .' ORDER BY due_at, operation_id LIMIT '.max(1, min(10, $limit)),
            $operationId === null ? [$now] : [$now,$operationId])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $key = [$row['peer'], $row['generation'], $row['operation_id']];
            if (!$this->store->query('UPDATE lanparty_outbox SET due_at=?'.$where.' AND due_at>=0 AND due_at<=?',
                [$now + 60, ...$key, $now])->rowCount()) {
                continue;
            }
            $peer = $this->store->peer($row['peer']);
            $obsolete = !$peer || $peer['generation'] !== $row['generation']
                || ($peer['revoked'] && $row['operation'] !== 'peer.revoke');
            if (!$obsolete && !$peer['approved'] && !in_array($row['operation'], ['peer.approve', 'peer.revoke'], true)) {
                continue;
            }
            $reply = $obsolete ? true : $send($row);
            if ($reply === true || ($reply['ok'] ?? false) === true) {
                $this->store->query('DELETE FROM lanparty_outbox'.$where, $key);
            } elseif (in_array($reply['error'] ?? null, ['conflict', 'bad_request', 'too_large'], true)) {
                $this->store->query('UPDATE lanparty_outbox SET due_at=-1'.$where, $key);
            }
        }
    }
}
