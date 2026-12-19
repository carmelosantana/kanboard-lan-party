<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\LanParty\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\LanParty\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $pdo->exec("INSERT INTO lanparty_scores (game_slug, user_id, score, created_at, name_snapshot)
            VALUES ('game', 1, 10, 123, 'Original')");

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame('Original', $db->table('lanparty_scores')->findOneColumn('name_snapshot'));
        $this->assertSame(0, (int) $db->table('lanparty_scores')->findOneColumn('is_admin'));
    }
}
