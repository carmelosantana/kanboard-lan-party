<?php
namespace Kanboard\Plugin\LanParty\Model;

use JsonException;

final class PeerDispatcher
{
    public const MAX_BYTES = 524288;
    private array $handlers = [];

    public function __construct(private readonly PeerStore $store, private readonly string $origin)
    {
    }

    public function register(string $operation, callable $authorize, callable $apply): void
    {
        $this->handlers[$operation] = [$authorize, $apply, false];
    }

    public function registerRead(string $operation, callable $authorize, callable $read): void
    {
        $this->handlers[$operation] = [$authorize, $read, true];
    }

    public static function status(array $result): int
    {
        return match ($result['error'] ?? null) {
            null => 200, 'forbidden' => 403, 'too_large' => 413, 'conflict', 'replay' => 409,
            'rate_limited' => 429, 'unavailable' => 503, default => 400,
        };
    }

    public function receive(string $identity, string $body, int $now): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            return ['error' => 'too_large'];
        }
        try {
            $wire = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            if (!is_object($wire) || !is_object($wire->payload ?? null)) {
                return ['error' => 'bad_request'];
            }
            $message = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['error' => 'bad_request'];
        }
        if (!is_array($message) || count($message) !== 9 || ($message['version'] ?? null) !== 1
            || !is_array($message['payload'] ?? null) || !is_int($message['expires_at'] ?? null)) {
            return ['error' => 'bad_request'];
        }
        foreach (['operation', 'operation_id', 'generation', 'nonce'] as $name) {
            if (!is_string($message[$name] ?? null) || !preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', $message[$name])) {
                return ['error' => 'bad_request'];
            }
        }
        $op = $message['operation'];
        if (!PeerTransport::validOrigin($identity) || !PeerTransport::validOrigin($this->origin)
            || ($message['sender'] ?? null) !== $identity || ($message['recipient'] ?? null) !== $this->origin
            || $message['expires_at'] <= $now || $message['expires_at'] > $now + 120 || !isset($this->handlers[$op])) {
            return ['error' => 'forbidden'];
        }
        return $this->store->transaction(function () use ($message, $identity, $now, $op, $wire) {
            $key = [$identity, $message['generation']];
            $peer = $this->store->lockPeer($identity);
            [$authorize, $apply, $readOnly] = $this->handlers[$op];
            $payload = $message['payload'];
            if (!$peer || $peer['generation'] !== $key[1] || ($peer['revoked'] && $op !== 'peer.revoke')
                || (!$peer['approved'] && !in_array($op, ['peer.approve', 'peer.revoke'], true))
                || !$authorize($identity, $payload, $now)) {
                return ['error' => 'forbidden'];
            }
            $this->store->query('DELETE FROM lanparty_nonces WHERE peer=? AND expires_at<=?', [$identity, $now]);
            $nonceKey = [...$key, $message['nonce']];
            if ($this->store->query('SELECT 1 FROM lanparty_nonces WHERE peer=? AND generation=? AND nonce=?', $nonceKey)->fetchColumn()) {
                return ['error' => 'replay'];
            }
            $this->store->query('INSERT INTO lanparty_nonces (peer,generation,nonce,expires_at) VALUES (?,?,?,?)',
                [...$nonceKey, $message['expires_at']]);
            // Always re-read live state. In particular, private saves must never enter receipts.
            if ($readOnly) {
                return $apply($identity, $payload);
            }
            $id = [...$key, $message['operation_id']];
            $hash = hash('sha256', json_encode([$op, $wire->payload], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $receipt = $this->store->query('SELECT request_hash,result_json FROM lanparty_receipts
                WHERE peer=? AND generation=? AND operation_id=?', $id)->fetch(\PDO::FETCH_ASSOC);
            if ($receipt) {
                return $hash === $receipt['request_hash']
                    ? json_decode($receipt['result_json'], true, 64, JSON_THROW_ON_ERROR)
                    : ['error' => 'conflict'];
            }
            // Keep the nonce consumed, but let a fresh request retry a failed operation.
            $this->store->query('SAVEPOINT lanparty_apply');
            $result = $apply($identity, $payload);
            if (isset($result['error'])) {
                $this->store->query('ROLLBACK TO SAVEPOINT lanparty_apply');
                return $result;
            }
            $this->store->query('RELEASE SAVEPOINT lanparty_apply');
            $this->store->query('INSERT INTO lanparty_receipts (peer,generation,operation_id,request_hash,result_json)
                VALUES (?,?,?,?,?)', [...$id, $hash, json_encode($result, JSON_THROW_ON_ERROR)]);
            return $result;
        });
    }
}
