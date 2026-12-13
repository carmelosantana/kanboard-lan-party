<?php
require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Request\RequestParser;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\LanParty\Api\LanPartyProcedure;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\SaveModel;
use Kanboard\Plugin\LanParty\Model\ScoreService;
use Kanboard\Plugin\LanParty\Plugin;
use Kanboard\Plugin\LanParty\Schema;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;

class LanPartyProcedureTest extends Base
{
    private const FIXTURES = __DIR__.'/fixtures/games';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        Schema\version_1($pdo);
        Schema\version_2($pdo);
        Schema\version_3($pdo);
        $_SESSION['user'] = $this->container['userModel']->getById(1);
    }

    private function useFixtureRegistry(): void
    {
        $entries = ['good' => ['saltroad', 'pinball'], 'scored' => ['arcade', 'ranked']];
        $registrations = [];
        foreach ($entries as $plugin => $slugs) {
            foreach ($slugs as $slug) {
                $registrations[] = [
                    'plugin' => $plugin,
                    'path' => self::FIXTURES.'/'.$plugin.'/Games/'.$slug,
                ];
            }
        }
        $this->container['lanpartyGames'] = $registrations;
        $this->container['configModel']->save(['lanparty_disabled' => 'pinball']);
        $this->container['memoryCache']->flush();
        $this->container['gameRegistry'] = new GameRegistry($this->container, self::FIXTURES);
        $this->container['lanpartyScores'] = new ScoreService($this->container);
    }

    public function testGamesExposeOnlyPublicManifestFieldsAndDefaults(): void
    {
        // Kills: listing disabled games, leaking manifest keys, or omitting defaults.
        $procedure = new LanPartyProcedure($this->container);
        $this->useFixtureRegistry();
        $this->assertSame([
            [
                'slug' => 'saltroad',
                'title' => 'Saltroad',
                'tagline' => '',
                'version' => '0.1.0',
                'kind' => 'original',
                'players' => ['min' => 1, 'max' => 1],
                'modes' => ['solo'],
                'scoring' => null,
            ],
            [
                'slug' => 'arcade',
                'title' => 'Arcade',
                'tagline' => '',
                'version' => '0.1.0',
                'kind' => 'original',
                'players' => ['min' => 1, 'max' => 1],
                'modes' => ['solo'],
                'scoring' => ['order' => 'high', 'unit' => 'points', 'ruleset' => '1', 'modes' => []],
            ],
            [
                'slug' => 'ranked',
                'title' => 'Ranked Arcade',
                'tagline' => 'Choose a board.',
                'version' => '0.2.0',
                'kind' => 'original',
                'players' => ['min' => 1, 'max' => 2],
                'modes' => ['solo', 'async'],
                'scoring' => [
                    'order' => 'high',
                    'unit' => 'points',
                    'ruleset' => 'v2',
                    'modes' => [['id' => 'sprint', 'label' => 'Sprint'], ['id' => 'classic', 'label' => 'Classic']],
                ],
            ],
        ], $procedure->getLanPartyGames());
    }

    public function testSaveIsScopedToTheCallerAndReturnsStoredText(): void
    {
        // Kills: looking up saves by slug alone, decoding the JSON, or returning extra row keys.
        $procedure = new LanPartyProcedure($this->container);
        $this->useFixtureRegistry();
        $other = $this->createPlayer('other');
        $this->insertSave(1, 'saltroad', ' { "0": 1 } ', 123);
        $this->insertSave($other, 'saltroad', '{}', 456);
        $this->insertSave($other, 'arcade', '[]', 789);

        $this->assertSame(['slug' => 'saltroad', 'updated_at' => 123, 'data' => ' { "0": 1 } '], $procedure->getLanPartySave('saltroad'));
        $this->assertNull($procedure->getLanPartySave('arcade'));
        $_SESSION['user'] = $this->container['userModel']->getById($other);
        $this->assertSame(['slug' => 'saltroad', 'updated_at' => 456, 'data' => '{}'], $procedure->getLanPartySave('saltroad'));
    }

    public function testSaveReturnsNullForAbsentOrInvalidGames(): void
    {
        // Kills: reading orphaned/disabled saves or assuming slug is a string.
        $procedure = new LanPartyProcedure($this->container);
        $this->useFixtureRegistry();
        foreach (['missing', 'pinball', '../saltroad'] as $slug) {
            $this->insertSave(1, $slug, '{}', 123);
        }

        foreach (['saltroad', 'missing', 'pinball', '../saltroad', ['saltroad']] as $slug) {
            $this->assertNull($procedure->getLanPartySave($slug), var_export($slug, true));
        }
    }

    public function testScoresProjectAndRankTheCurrentBoardWithClampedLimits(): void
    {
        // Kills: leaking internal score fields, picking another board, or skipping limit normalization.
        $procedure = new LanPartyProcedure($this->container);
        $this->useFixtureRegistry();
        for ($i = 1; $i <= 101; $i++) {
            $lastPlayer = $this->createPlayer('player'.$i, 'Player '.$i);
            $this->insertScore($lastPlayer, $i);
        }
        $this->insertScore(1, 500, ['season' => '1']);
        $this->insertScore(1, 600, ['mode' => 'classic']);
        $this->insertScore(1, 700, ['list' => 'bots']);

        $board = $procedure->getLanPartyScores('ranked', '', 'humans', 500);
        $this->assertCount(100, $board);
        $this->assertSame([
            'rank' => 1, 'user_id' => $lastPlayer, 'name' => 'Player 101', 'score' => 101, 'level' => 'day-1', 'date' => 123,
        ], $board[0]);
        foreach ($board as $row) {
            $this->assertSame(['rank', 'user_id', 'name', 'score', 'level', 'date'], array_keys($row));
        }
        $this->assertSame([$board[0]], $procedure->getLanPartyScores('ranked', '', 'humans', 0));
        $this->assertSame(array_slice($board, 0, 10), $procedure->getLanPartyScores('ranked', '', 'humans', 'abc'));
        $this->assertSame(array_slice($board, 0, 2), $procedure->getLanPartyScores('ranked', '', 'humans', '002'));
        $this->assertSame(array_slice($board, 0, 10), $procedure->getLanPartyScores('ranked', '', 'humans', 2.0));
        $this->assertSame([600], array_column($procedure->getLanPartyScores('ranked', 'classic'), 'score'));
        $this->assertSame([700], array_column($procedure->getLanPartyScores('ranked', '', 'bots'), 'score'));
        $this->container['gameRegistry']->setEnabled('ranked', false);
        $this->assertNull($procedure->getLanPartyScores('ranked'));
    }

    public function testScoresRejectInvalidBoardParameters(): void
    {
        // Kills: accepting undeclared modes or lists, or using a board for an invalid game.
        $procedure = new LanPartyProcedure($this->container);
        $this->useFixtureRegistry();
        $this->assertSame([], $procedure->getLanPartyScores('arcade'));
        foreach ([
            ['missing'], ['saltroad'], [['ranked']], ['ranked', 'missing'], ['ranked', ['sprint']],
            ['ranked', '', 'everyone'], ['ranked', '', ['humans']], ['arcade', 'sprint'],
        ] as $params) {
            $this->assertNull($procedure->getLanPartyScores(...$params), var_export($params, true));
        }
    }

    public static function unauthenticatedCalls(): iterable
    {
        foreach ([
            'getLanPartyGames' => [],
            'getLanPartySave' => ['saltroad'],
            'getLanPartyScores' => ['ranked'],
        ] as $method => $params) {
            yield $method.' without a user' => [$method, $params, false];
            yield $method.' with an application token' => [$method, $params, true];
        }
    }

    /** @dataProvider unauthenticatedCalls */
    #[DataProvider('unauthenticatedCalls')]
    public function testEachMethodRequiresAPersonalUser(string $method, array $params, bool $applicationToken): void
    {
        // Kills: dropping either authentication check from any of the three RPC methods.
        $procedure = new LanPartyProcedure($this->container);
        $this->useFixtureRegistry();
        $this->container['api'] = new Server('', $applicationToken ? ['PHP_AUTH_USER' => 'jsonrpc'] : []);
        if (! $applicationToken) {
            $_SESSION['user'] = ['id' => 0];
        }

        $this->expectException(AccessDeniedException::class);
        $procedure->$method(...$params);
    }

    public function testOnlyTheThreeNamedProceduresAreReachable(): void
    {
        // Kills: registering the whole object, which lets a caller invoke its constructor and get a 500.
        $server = new Server();
        $this->container['api'] = $server;
        (new Plugin($this->container))->initialize();
        $handler = $server->getProcedureHandler();
        $public = array_map(fn ($m) => $m->getName(), (new \ReflectionClass(LanPartyProcedure::class))->getMethods(\ReflectionMethod::IS_PUBLIC));
        $this->assertSame(array_merge(['__construct'], LanPartyProcedure::METHODS), $public);
        foreach (['__construct', '__get', '__destruct', 'model'] as $name) {
            try {
                $handler->executeProcedure($name, [[]]);
                $this->fail($name.' is reachable over JSON-RPC');
            } catch (\BadFunctionCallException $e) {
                $this->assertSame('Unable to find the procedure', $e->getMessage());
            }
        }
    }

    public function testPluginRegistersProceduresAndParserReturnsNullForWrongType(): void
    {
        // Kills: omitting RPC registration or letting dispatcher type errors escape.
        $server = new Server();
        $this->container['api'] = $server;
        (new Plugin($this->container))->initialize();
        $this->useFixtureRegistry();
        $handler = $server->getProcedureHandler();
        $this->assertSame(['saltroad', 'arcade', 'ranked'], array_column($handler->executeProcedure('getLanPartyGames'), 'slug'));
        $this->assertSame([], $handler->executeProcedure('getLanPartyScores', ['slug' => 'ranked']));

        $response = RequestParser::create()
            ->withProcedureHandler($handler)
            ->withMiddlewareHandler($server->getMiddlewareHandler())
            ->withPayload([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'getLanPartySave',
                'params' => ['slug' => ['saltroad']],
            ])
            ->parse();
        $this->assertSame(['jsonrpc' => '2.0', 'result' => null, 'id' => 1], json_decode($response, true));
    }

    public function testPluginInitializesWithoutAnApiServer(): void
    {
        // Kills: registering RPC methods unconditionally during non-API bootstrap.
        (new Plugin($this->container))->initialize();
        $this->assertFalse(isset($this->container['api']));
    }

    private function createPlayer(string $username, string $name = ''): int
    {
        return $this->container['userModel']->create([
            'username' => $username, 'name' => $name, 'email' => $username.'@example.test', 'role' => Role::APP_USER,
        ]);
    }

    private function insertSave(int $userId, string $slug, string $data, int $updatedAt): void
    {
        $this->assertTrue($this->container['db']->table(SaveModel::TABLE)->insert([
            'user_id' => $userId, 'game_slug' => $slug, 'data' => $data, 'updated_at' => $updatedAt,
        ]));
    }

    private function insertScore(int $userId, int $score, array $board = []): void
    {
        $this->container['lanpartyScores']->insertRow($board + [
            'game_slug' => 'ranked',
            'user_id' => $userId,
            'score' => $score,
            'mode' => 'sprint',
            'season' => 'v2',
            'list' => 'humans',
            'trust' => 'server',
            'eligible' => 1,
            'is_admin' => (int) ($userId === 1),
            'name_snapshot' => 'Name at time of play',
            'level' => 'day-1',
            'meta' => null,
            'created_at' => 123,
        ]);
    }
}
