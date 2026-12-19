<?php
namespace Kanboard\Plugin\LanParty\Schema;

use PDO;

function createIdentityTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $tables = [
        'home_players' => 'user_id INTEGER PRIMARY KEY, player_id VARCHAR(64) NOT NULL UNIQUE,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE',
        'links' => 'peer VARCHAR(255) NOT NULL, generation VARCHAR(64) NOT NULL,
            link_id CHAR(64) NOT NULL, user_id INTEGER NOT NULL, home VARCHAR(255) NOT NULL,
            player_id VARCHAR(64), local_name VARCHAR(255) NOT NULL, remote_name VARCHAR(255),
            session_hash CHAR(64) NOT NULL, expires_at BIGINT NOT NULL, state VARCHAR(16) NOT NULL,
            changed_at BIGINT NOT NULL, PRIMARY KEY(link_id),
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE',
        'grants' => 'link_id CHAR(64) NOT NULL, service VARCHAR(32) NOT NULL,
            game_id VARCHAR(512) NOT NULL, PRIMARY KEY(link_id,service,game_id),
            FOREIGN KEY(link_id) REFERENCES lanparty_links(link_id) ON DELETE CASCADE',
    ];
    foreach ($tables as $table => $definition) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lanparty_$table ($definition)$suffix");
    }
}
