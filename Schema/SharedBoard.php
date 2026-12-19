<?php
namespace Kanboard\Plugin\LanParty\Schema;

use PDO;

function createSharedBoardTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_score_choices (
        user_id INTEGER NOT NULL, game_id VARCHAR(512) NOT NULL, local_player CHAR(32) NOT NULL,
        enabled SMALLINT NOT NULL, PRIMARY KEY(user_id,game_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )'.$suffix);
    // A digest of [origin, game_id, run_ref] fits the InnoDB index limit even with utf8mb4.
    $indexes = [
        'lanparty_shared_limits'=>'(origin,received_at)',
        'lanparty_shared_boards'=>'(game_id,ruleset,mode,list,score,finished_at)',
    ];
    $keys = '';
    if ($mysql) {
        foreach ($indexes as $name=>$columns) {
            $keys .= ", KEY $name $columns";
        }
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_shared_results (
        id CHAR(64) PRIMARY KEY, payload_hash CHAR(64) NOT NULL,
        origin VARCHAR(255) NOT NULL, game_id VARCHAR(512) NOT NULL, run_ref VARCHAR(64) NOT NULL,
        home VARCHAR(255) NOT NULL, player_id VARCHAR(64) NOT NULL, name VARCHAR(255) NOT NULL,
        ruleset VARCHAR(32) NOT NULL, mode VARCHAR(32) NOT NULL, list VARCHAR(8) NOT NULL,
        score BIGINT NOT NULL, finished_at BIGINT NOT NULL, received_at BIGINT NOT NULL,
        board_evidence VARCHAR(255), issuer VARCHAR(255), evidence_ref VARCHAR(255),
        attested_game VARCHAR(512), attested_ruleset VARCHAR(32), approval CHAR(32),
        reported_by INTEGER, delisted SMALLINT NOT NULL DEFAULT 0
        '.$keys.'
    )'.$suffix);
    if (!$mysql) {
        foreach ($indexes as $name=>$columns) {
            $pdo->exec("CREATE INDEX IF NOT EXISTS $name ON lanparty_shared_results $columns");
        }
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_score_verifiers (
        approval CHAR(32) PRIMARY KEY, issuer VARCHAR(255) NOT NULL, generation VARCHAR(64) NOT NULL,
        game_id VARCHAR(512) NOT NULL, ruleset VARCHAR(32) NOT NULL
    )'.$suffix);
}
