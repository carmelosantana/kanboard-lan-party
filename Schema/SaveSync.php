<?php
namespace Kanboard\Plugin\LanParty\Schema;

use PDO;

function createSaveSyncTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_save_versions (
        user_id INTEGER NOT NULL, game_slug VARCHAR(32) NOT NULL, revision CHAR(32) NOT NULL,
        PRIMARY KEY(user_id,game_slug), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_save_leases (
        link_id CHAR(64) NOT NULL, game_id VARCHAR(512) NOT NULL,
        lease_id CHAR(32) NOT NULL, expires_at BIGINT NOT NULL, PRIMARY KEY(link_id,game_id),
        FOREIGN KEY(link_id) REFERENCES lanparty_links(link_id) ON DELETE CASCADE
    )'.$suffix);
    // The local row in lanparty_saves is the offline draft. Keep only synchronization metadata here.
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_save_cursors (
        link_id CHAR(64) NOT NULL, game_id VARCHAR(512) NOT NULL, game_slug VARCHAR(32) NOT NULL,
        local_revision VARCHAR(64) NOT NULL, home_revision VARCHAR(64) NOT NULL,
        PRIMARY KEY(link_id,game_id), FOREIGN KEY(link_id) REFERENCES lanparty_links(link_id) ON DELETE CASCADE
    )'.$suffix);
}
