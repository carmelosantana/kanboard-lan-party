<?php
require_once 'tests/units/Base.php';

use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\LanParty\Schema;
use KanboardTests\units\Base;

class SchemaV3Test extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        Schema\version_1($this->pdo());
        Schema\version_2($this->pdo());
    }

    // Read the connection each time: a PDO kept in a property outlives the test (PHPUnit keeps finished
    // test objects), so Postgres refuses to drop the test database for the next test.
    private function pdo(): PDO
    {
        return $this->container['db']->getConnection();
    }

    private function addLegacyScore(int $userId): void
    {
        $insert = $this->pdo()->prepare(
            "INSERT INTO lanparty_scores (game_slug, user_id, score, created_at) VALUES ('pop', ?, 42, 1800000000)"
        );
        $insert->execute([$userId]);
    }

    // D1, D3, D4. Kills: leaving every row on humans, using username alone, or skipping v3 when loading the schema.
    public function testMigratesLegacyScoresWithAgentsInstalled(): void
    {
        $users = new UserModel($this->container);
        $users->create(['username' => 'amy', 'name' => 'Amy', 'role' => Role::APP_USER]);
        $users->create(['username' => 'cal', 'name' => '', 'role' => Role::APP_USER]);
        $users->create(['username' => 'bot', 'name' => 'Bot', 'role' => Role::APP_USER]);
        $users->create(['username' => 'dev', 'name' => null, 'role' => Role::APP_MANAGER]);
        $this->pdo()->exec("UPDATE users SET name = 'Site Admin' WHERE id = 1");

        // Stand in for the Agents plugin at the database layer used by the migration.
        $this->pdo()->exec('CREATE TABLE agents (agent_user_id INTEGER NOT NULL)');
        $this->pdo()->exec('INSERT INTO agents (agent_user_id) VALUES (4)');
        foreach ([1, 2, 3, 4, 5, 4] as $userId) {
            $this->addLegacyScore($userId);
        }

        Schema\version_3($this->pdo());

        $this->assertSame(0, (int) $this->pdo()->query("SELECT COUNT(*) FROM lanparty_scores WHERE trust <> 'client'")->fetchColumn());
        $rows = $this->pdo()->query('SELECT * FROM lanparty_scores ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            [1, 'humans', 1, 'Site Admin'],
            [2, 'humans', 0, 'Amy'],
            [3, 'humans', 0, 'cal'],
            [4, 'bots', 0, 'Bot'],
            [5, 'humans', 0, 'dev'],
            [4, 'bots', 0, 'Bot'],
        ], array_map(fn ($row) => [(int) $row['user_id'], $row['list'], (int) $row['is_admin'], $row['name_snapshot']], $rows));
        foreach ($rows as $row) {
            $this->assertSame('pop', $row['game_slug']);
            $this->assertSame(42, (int) $row['score']);
            $this->assertSame(1800000000, (int) $row['created_at']);
            $this->assertSame('', $row['mode']);
            $this->assertSame('1', $row['season']);
            $this->assertSame('client', $row['trust']);
            $this->assertSame(1, (int) $row['eligible']);
            $this->assertNull($row['run_ref']);
            $this->assertNull($row['shared_state']);
        }
    }

    // D4. Kills: querying agents unconditionally when the optional plugin's table is absent.
    public function testMigratesWithoutAgentsInstalled(): void
    {
        $this->addLegacyScore(1);

        Schema\version_3($this->pdo());

        $this->assertSame('humans', $this->pdo()->query('SELECT * FROM lanparty_scores')->fetch(PDO::FETCH_ASSOC)['list']);
    }

    // D1. Kills: removing the unique index, making run_ref mandatory, or deduplicating across games.
    public function testRunReferencesAreUniquePerGameWhenPresent(): void
    {
        Schema\version_3($this->pdo());

        $this->addLegacyScore(1);
        $this->addLegacyScore(1);
        $insert = $this->pdo()->prepare(
            "INSERT INTO lanparty_scores (game_slug, user_id, score, created_at, run_ref) VALUES (?, 1, 42, 1800000000, 'run-1')"
        );
        $this->assertTrue($insert->execute(['pop']));
        $this->assertTrue($insert->execute(['other']));
        $this->assertSame(2, (int) $this->pdo()->query('SELECT COUNT(*) FROM lanparty_scores WHERE run_ref IS NULL')->fetchColumn());

        try {
            $insert->execute(['pop']);
            $this->fail('A duplicate run reference within a game should violate the unique index');
        } catch (PDOException $e) {
            $this->assertStringStartsWith('23', (string) $e->getCode());
        }
    }

    // Kills: omitting the events table or a required column, or requiring a game for an all-games event.
    public function testCreatesEventsTable(): void
    {
        Schema\version_3($this->pdo());

        $this->assertSame(1, $this->pdo()->exec(
            "INSERT INTO lanparty_events (title, starts_at, ends_at, game_slug, created_by, created_at)
             VALUES ('Open weekend', 1800000000, 1800086400, NULL, 1, 1799990000)"
        ));
        $event = $this->pdo()->query('SELECT id, game_slug FROM lanparty_events')->fetch(PDO::FETCH_ASSOC);
        $this->assertGreaterThan(0, (int) $event['id']);
        $this->assertNull($event['game_slug']);
    }
}
