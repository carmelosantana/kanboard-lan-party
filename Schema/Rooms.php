<?php
namespace Kanboard\Plugin\LanParty\Schema;

use PDO;

function createRoomTables(PDO $pdo): void
{
    $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_rooms (
        room_id CHAR(32) PRIMARY KEY, owner_id INTEGER NOT NULL, slug VARCHAR(32) NOT NULL,
        game_id VARCHAR(512) NOT NULL, protocol VARCHAR(64) NOT NULL, mode VARCHAR(64) NOT NULL,
        visibility VARCHAR(16) NOT NULL DEFAULT \'friends\', started SMALLINT NOT NULL DEFAULT 0,
        capacity INTEGER NOT NULL, revision INTEGER NOT NULL, closed SMALLINT NOT NULL,
        FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE
    )'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_room_members (
        room_id CHAR(32) NOT NULL, attempt CHAR(32) NOT NULL, peer VARCHAR(255) NOT NULL,
        generation VARCHAR(64) NOT NULL, friendship VARCHAR(64) NOT NULL, player_id VARCHAR(64) NOT NULL, proof_hash CHAR(64) NOT NULL,
        state VARCHAR(16) NOT NULL, expires_at BIGINT NOT NULL, PRIMARY KEY(room_id,attempt),
        FOREIGN KEY(room_id) REFERENCES lanparty_rooms(room_id) ON DELETE CASCADE
    )'.$suffix);
}
