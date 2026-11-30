<?php
namespace Kanboard\Plugin\LanParty\Schema;

const VERSION = 3;

function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_scores (
        id INT NOT NULL AUTO_INCREMENT,
        game_slug VARCHAR(32) NOT NULL,
        user_id INT NOT NULL,
        score BIGINT NOT NULL,
        level VARCHAR(32) NULL,
        seed VARCHAR(64) NULL,
        meta TEXT NULL,
        created_at BIGINT NOT NULL,
        PRIMARY KEY(id),
        INDEX lanparty_scores_game_score_idx (game_slug, score),
        INDEX lanparty_scores_user_game_idx (user_id, game_slug),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_saves (
        user_id INT NOT NULL,
        game_slug VARCHAR(32) NOT NULL,
        data MEDIUMTEXT,
        updated_at BIGINT NOT NULL,
        PRIMARY KEY(user_id, game_slug),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

// Single-use run tokens: a score is accepted only with one (stored as a SHA-256 hash), at most one per player and game.
function version_2($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_runs (
        token_hash CHAR(64) NOT NULL,
        user_id INT NOT NULL,
        game_slug VARCHAR(32) NOT NULL,
        issued_at BIGINT NOT NULL,
        PRIMARY KEY(token_hash),
        INDEX lanparty_runs_user_idx (user_id, issued_at),
        UNIQUE INDEX lanparty_runs_user_game_idx (user_id, game_slug),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

function version_3($pdo)
{
    $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN mode VARCHAR(32) NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN season VARCHAR(32) NOT NULL DEFAULT '1'");
    $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN list VARCHAR(8) NOT NULL DEFAULT 'humans'");
    $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN trust VARCHAR(8) NOT NULL DEFAULT 'client'");
    $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN eligible SMALLINT NOT NULL DEFAULT 1');
    $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN is_admin SMALLINT NOT NULL DEFAULT 0');
    $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN name_snapshot VARCHAR(255) NULL');
    $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN run_ref VARCHAR(64) NULL');
    $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN shared_state VARCHAR(8) NULL');

    $pdo->exec("UPDATE lanparty_scores SET is_admin = 1 WHERE user_id IN (SELECT id FROM users WHERE role = 'app-admin')");
    $pdo->exec('UPDATE lanparty_scores SET name_snapshot = (
        SELECT CASE WHEN LENGTH(name) > 0 THEN name ELSE username END
        FROM users WHERE users.id = lanparty_scores.user_id
    )');

    $hasAgents = $pdo->query("SELECT 1 FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'agents' AND table_type = 'BASE TABLE'")->fetchColumn();
    if ($hasAgents) {
        $pdo->exec("UPDATE lanparty_scores SET list = 'bots' WHERE user_id IN (SELECT agent_user_id FROM agents)");
    }

    $pdo->exec('CREATE INDEX lanparty_scores_board_idx ON lanparty_scores(game_slug, mode, season, list, eligible, score)');
    $pdo->exec('CREATE UNIQUE INDEX lanparty_scores_run_ref_idx ON lanparty_scores(game_slug, run_ref)');

    $pdo->exec('CREATE TABLE lanparty_events (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(60) NOT NULL,
        starts_at BIGINT NOT NULL,
        ends_at BIGINT NOT NULL,
        game_slug VARCHAR(32) NULL,
        created_by INTEGER NOT NULL,
        created_at BIGINT NOT NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    $pdo->exec('CREATE INDEX lanparty_events_window_idx ON lanparty_events(starts_at, ends_at)');
}
