<?php
namespace Kanboard\Plugin\LanPartyPilot\Schema;

const VERSION = 1;

function version_1($pdo)
{
    $suffix = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    foreach ([
        'matches'=>'match_id VARCHAR(64) PRIMARY KEY, game_slug VARCHAR(32) NOT NULL, seed VARCHAR(64) NOT NULL,
            roster TEXT NOT NULL, revision INTEGER NOT NULL, state_json TEXT NOT NULL',
        'turns'=>'match_id VARCHAR(64) NOT NULL, turn_no INTEGER NOT NULL, seat INTEGER NOT NULL,
            step_size INTEGER NOT NULL, state_json TEXT NOT NULL, PRIMARY KEY(match_id,turn_no)',
        'consent'=>'match_id VARCHAR(64) PRIMARY KEY, attempt CHAR(32) NOT NULL,
            roster_hash CHAR(64) NOT NULL, expires_at BIGINT NOT NULL, votes INTEGER NOT NULL,
            closed VARCHAR(16) NOT NULL',
        'messages'=>'match_id VARCHAR(64) NOT NULL, attempt VARCHAR(64) NOT NULL, seat INTEGER NOT NULL,
            sequence_no INTEGER NOT NULL, payload TEXT NOT NULL, expires_at BIGINT NOT NULL,
            PRIMARY KEY(match_id,attempt,seat,sequence_no)',
    ] as $name=>$fields) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lanparty_pilot_$name ($fields)$suffix");
    }
}
