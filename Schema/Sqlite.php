<?php
namespace Kanboard\Plugin\LanParty\Schema;

const VERSION = 9;

function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_scores (
        "id" INTEGER PRIMARY KEY,
        "game_slug" VARCHAR(32) NOT NULL,
        "user_id" INTEGER NOT NULL,
        "score" BIGINT NOT NULL,
        "level" VARCHAR(32) NULL,
        "seed" VARCHAR(64) NULL,
        "meta" TEXT NULL,
        "created_at" INTEGER NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS lanparty_scores_game_score_idx ON lanparty_scores(game_slug, score)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS lanparty_scores_user_game_idx ON lanparty_scores(user_id, game_slug)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_saves (
        "user_id" INTEGER NOT NULL,
        "game_slug" VARCHAR(32) NOT NULL,
        "data" TEXT,
        "updated_at" INTEGER NOT NULL,
        PRIMARY KEY(user_id, game_slug),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
}

// Single-use run tokens: a score is accepted only with one (stored as a SHA-256 hash), at most one per player and game.
function version_2($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_runs (
        "token_hash" CHAR(64) PRIMARY KEY,
        "user_id" INTEGER NOT NULL,
        "game_slug" VARCHAR(32) NOT NULL,
        "issued_at" INTEGER NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS lanparty_runs_user_idx ON lanparty_runs(user_id, issued_at)');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS lanparty_runs_user_game_idx ON lanparty_runs(user_id, game_slug)');
}

function version_3($pdo)
{
    // Keep the name, role and list recorded when each score was submitted.
    $backfill = !has_column($pdo, 'lanparty_scores', 'name_snapshot');
    if (!has_column($pdo, 'lanparty_scores', 'mode')) {
        $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN mode VARCHAR(32) NOT NULL DEFAULT ''");
    }
    if (!has_column($pdo, 'lanparty_scores', 'season')) {
        $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN season VARCHAR(32) NOT NULL DEFAULT '1'");
    }
    if (!has_column($pdo, 'lanparty_scores', 'list')) {
        $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN list VARCHAR(8) NOT NULL DEFAULT 'humans'");
    }
    if (!has_column($pdo, 'lanparty_scores', 'trust')) {
        $pdo->exec("ALTER TABLE lanparty_scores ADD COLUMN trust VARCHAR(8) NOT NULL DEFAULT 'client'");
    }
    if (!has_column($pdo, 'lanparty_scores', 'eligible')) {
        $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN eligible SMALLINT NOT NULL DEFAULT 1');
    }
    if (!has_column($pdo, 'lanparty_scores', 'is_admin')) {
        $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN is_admin SMALLINT NOT NULL DEFAULT 0');
    }
    if ($backfill) {
        $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN name_snapshot VARCHAR(255) NULL');
    }
    if (!has_column($pdo, 'lanparty_scores', 'run_ref')) {
        $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN run_ref VARCHAR(64) NULL');
    }
    if (!has_column($pdo, 'lanparty_scores', 'shared_state')) {
        $pdo->exec('ALTER TABLE lanparty_scores ADD COLUMN shared_state VARCHAR(8) NULL');
    }

    if ($backfill) {
        $pdo->exec("UPDATE lanparty_scores SET is_admin = 1 WHERE user_id IN (SELECT id FROM users WHERE role = 'app-admin')");
        $pdo->exec('UPDATE lanparty_scores SET name_snapshot = (
            SELECT CASE WHEN LENGTH(name) > 0 THEN name ELSE username END
            FROM users WHERE users.id = lanparty_scores.user_id
        )');

        $hasAgents = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'agents'")->fetchColumn();
        if ($hasAgents) {
            $pdo->exec("UPDATE lanparty_scores SET list = 'bots' WHERE user_id IN (SELECT agent_user_id FROM agents)");
        }
    }

    $pdo->exec('CREATE INDEX IF NOT EXISTS lanparty_scores_board_idx ON lanparty_scores(game_slug, mode, season, list, eligible, score)');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS lanparty_scores_run_ref_idx ON lanparty_scores(game_slug, run_ref)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lanparty_events (
        id INTEGER PRIMARY KEY,
        title VARCHAR(60) NOT NULL,
        starts_at BIGINT NOT NULL,
        ends_at BIGINT NOT NULL,
        game_slug VARCHAR(32) NULL,
        created_by INTEGER NOT NULL,
        created_at BIGINT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS lanparty_events_window_idx ON lanparty_events(starts_at, ends_at)');
}

function has_column($pdo, string $table, string $column): bool
{
    foreach ($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if ($row['name'] === $column) {
            return true;
        }
    }

    return false;
}

function version_4($pdo)
{
    require_once __DIR__.'/Federation.php';
    createPeerTables($pdo);
}

function version_5($pdo)
{
    require_once __DIR__.'/Identity.php';
    createIdentityTables($pdo);
}

function version_6($pdo)
{
    require_once __DIR__.'/SaveSync.php';
    createSaveSyncTables($pdo);
}

function version_7($pdo)
{
    require_once __DIR__.'/SharedBoard.php';
    createSharedBoardTables($pdo);
}

function version_8($pdo)
{
    require_once __DIR__.'/Social.php';
    createSocialTables($pdo);
}

function version_9($pdo)
{
    require_once __DIR__.'/Rooms.php';
    createRoomTables($pdo);
}
