<?php
namespace Kanboard\Plugin\LanParty\Schema;

use PDO;

function createSocialTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $tables = [
        'invites' => 'invite_id CHAR(64) PRIMARY KEY, user_id INTEGER NOT NULL, peer VARCHAR(255) NOT NULL,
            player CHAR(64) NOT NULL, friendship CHAR(64) NOT NULL, outgoing SMALLINT NOT NULL,
            offer TEXT, room VARCHAR(64), deadline BIGINT, state VARCHAR(16) NOT NULL,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE',
        'activity' => 'user_id INTEGER PRIMARY KEY, enabled SMALLINT NOT NULL, hidden SMALLINT NOT NULL,
            slug VARCHAR(32), room VARCHAR(64), protocol VARCHAR(64), expires_at BIGINT NOT NULL DEFAULT 0,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE',
        'friends' => 'user_id INTEGER NOT NULL, peer VARCHAR(255) NOT NULL, generation VARCHAR(64) NOT NULL,
            player CHAR(64) NOT NULL, local_rev BIGINT NOT NULL DEFAULT 0, remote_rev BIGINT NOT NULL DEFAULT 0,
            local_yes SMALLINT NOT NULL DEFAULT 0, remote_yes SMALLINT NOT NULL DEFAULT 0,
            blocked SMALLINT NOT NULL DEFAULT 0, PRIMARY KEY(user_id,peer,player),
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE',
    ];
    foreach ($tables as $table => $definition) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lanparty_$table ($definition)$suffix");
    }
}
