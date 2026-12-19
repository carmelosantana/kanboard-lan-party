<?php
namespace Kanboard\Plugin\LanParty\Model;

use PDO;
use PDOStatement;
use Throwable;

final class PeerStore
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function query(string $sql, array $args = []): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public function inTransaction(): bool
    {
        return $this->db->inTransaction();
    }

    public function transaction(callable $write): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $write();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function enroll(string $origin, string $generation): void
    {
        $this->query('INSERT INTO lanparty_peers (peer,generation) VALUES (?,?)', [$origin, $generation]);
    }

    public function peer(string $origin): ?array
    {
        return $this->query('SELECT * FROM lanparty_peers WHERE peer=?', [$origin])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function lockClause(): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === "sqlite" ? "" : " FOR UPDATE";
    }

    public function lockPeer(string $origin): ?array
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->query('UPDATE lanparty_peers SET approved=approved WHERE peer=?', [$origin]);
            return $this->peer($origin);
        }
        return $this->query('SELECT * FROM lanparty_peers WHERE peer=? FOR UPDATE', [$origin])->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
