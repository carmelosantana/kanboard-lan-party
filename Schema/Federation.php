<?php
namespace Kanboard\Plugin\LanParty\Schema;

use PDO;

function createPeerTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $tables = [
        'peers' => 'peer VARCHAR(255) PRIMARY KEY, generation VARCHAR(64) NOT NULL,
            approved SMALLINT NOT NULL DEFAULT 0, revoked SMALLINT NOT NULL DEFAULT 0',
        'pairings' => 'peer VARCHAR(255) NOT NULL, generation VARCHAR(64) NOT NULL,
            expires_at BIGINT NOT NULL, PRIMARY KEY(peer,generation)',
        'peer_games' => 'peer VARCHAR(255) NOT NULL, slug VARCHAR(32) NOT NULL,
            game_id VARCHAR(512) NOT NULL, protocols TEXT NOT NULL, PRIMARY KEY(peer,slug)',
        'nonces' => 'peer VARCHAR(255) NOT NULL, generation VARCHAR(64) NOT NULL,
            nonce VARCHAR(64) NOT NULL, expires_at BIGINT NOT NULL, PRIMARY KEY(peer,generation,nonce)',
        'receipts' => "peer VARCHAR(255) NOT NULL, generation VARCHAR(64) NOT NULL,
            operation_id VARCHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL,
            result_json $text NOT NULL, PRIMARY KEY(peer,generation,operation_id)",
        'outbox' => "peer VARCHAR(255) NOT NULL, generation VARCHAR(64) NOT NULL,
            operation_id VARCHAR(64) NOT NULL, operation VARCHAR(64) NOT NULL,
            payload $text NOT NULL, due_at BIGINT NOT NULL, PRIMARY KEY(peer,generation,operation_id)",
    ];
    foreach ($tables as $table => $definition) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lanparty_$table ($definition)$suffix");
    }
}
