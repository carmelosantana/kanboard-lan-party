<?php
require_once 'tests/units/Base.php';

use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\LanParty\Model\AgentFilter;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\ScoreModel;
use Kanboard\Plugin\LanParty\Model\ScoreRejected;
use Kanboard\Plugin\LanParty\Model\ScoreService;
use Kanboard\Plugin\LanParty\Schema;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;

class ScoreServiceTest extends Base
{
    private AgentFilter $agents;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        Schema\version_1($pdo);
        Schema\version_3($pdo);

        $users = new UserModel($this->container);
        $users->create(['username' => 'amy', 'name' => 'Amy', 'role' => Role::APP_ADMIN]);
        $users->create(['username' => 'bot', 'role' => Role::APP_USER]);

        $registry = $this->createMock(GameRegistry::class);
        $registry->method('get')->willReturnMap([
            ['arcade', ['slug' => 'arcade', 'scoring' => ['max' => 100, 'order' => 'high', 'ruleset' => 'v2']]],
            ['deal', ['slug' => 'deal', 'launch' => ['plugin' => 'Deal'], 'scoring' => [
                'max' => 100, 'order' => 'low', 'ruleset' => '1',
                'modes' => [['id' => 'hard', 'label' => 'Hard'], ['id' => 'easy', 'label' => 'Easy']],
            ]]],
            ['shared', ['slug'=>'shared','scoring'=>['shared'=>true,'order'=>'high','ruleset'=>'1']]],
            ['unbounded', ['slug' => 'unbounded']],
        ]);
        $this->container['gameRegistry'] = $registry;
        $this->agents = $this->createMock(AgentFilter::class);
        $this->agents->method('agentIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect($ids, [3])));
    }

    private function row(string $runRef): array
    {
        return $this->container['db']->table('lanparty_scores')->eq('run_ref', $runRef)->findOne();
    }

    // D1, D2, D3, D4. Kills: dropping a board-key or eligibility filter, reversing low order,
    // ranking repeated runs, or using the wrong tie-break or finish metadata.
    public function testTopRanksEligibleBestRunsOnOneBoard(): void
    {
        $scores = new ScoreService($this->container, $this->agents);
        $board = ['mode' => 'hard', 'season' => '1'];
        (new UserModel($this->container))->create(['username' => 'cal', 'role' => Role::APP_USER]);
        foreach ([
            [4, 20, 'cal', 110, []],
            [2, 20, 'amy', 110, ['level' => 'first']],
            [2, 20, 'same-time', 110, ['level' => 'repeat']],
            [2, 25, 'worse', 105, []],
            [1, 20, 'earlier', 100, []],
            [3, 1, 'agent', 105, []],
            [2, 1, 'ineligible', 90, ['eligible' => false]],
            [2, 20, 'ineligible-tie', 90, ['eligible' => false]],
            [2, 2, 'other-mode', 90, ['mode' => 'easy']],
            [2, 3, 'other-season', 90, ['season' => 'old']],
        ] as [$user, $score, $ref, $time, $opts]) {
            $scores->record('deal', $user, $score, $opts + ['run_ref' => $ref, 'finished_at' => $time] + $board);
        }
        $rows = $scores->top('deal', 'hard', '1', 'humans', 10);
        $this->assertSame([1, 2, 4], array_column($rows, 'user_id'));
        $this->assertSame([1, 2, 3], array_column($rows, 'rank'));
        $this->assertSame([
            'rank' => 2, 'user_id' => 2, 'name' => 'Amy', 'score' => 20, 'level' => 'first', 'date' => 110,
            'trust' => 'server', 'is_admin' => 1,
        ], $rows[1]);
        $this->assertSame([3], array_column($scores->top('deal', 'hard', '1', 'bots', 10), 'user_id'));
        $this->assertSame([2], array_column($scores->top('deal', 'hard', '1', 'humans', 1, 110), 'user_id'));
        $this->assertSame(2, $scores->rankOf('deal', 2, 'hard', '1', 'humans'));
        $this->assertSame(0, $scores->rankOf('deal', 3, 'hard', '1', 'humans'));
        $this->assertSame(20, $scores->best('deal', 2, 'hard', '1'));
        $this->assertSame(2, $scores->best('deal', 2, 'easy', '1'));
        $this->assertSame(3, $scores->best('deal', 2, 'hard', 'old'));
    }

    // D3, D4. Kills: omitting inactive-user filtering, ranking past seasons with live names,
    // listing another game's seasons, repeating a season, or sorting the current season with the rest.
    public function testCurrentSeasonUsesActiveUsersAndPastSeasonsKeepFinishNames(): void
    {
        $scores = new ScoreService($this->container, $this->agents);
        foreach (['v2', 'v2', 'v3', 'v1'] as $index => $season) {
            $scores->record('arcade', 2, 50, ['run_ref' => 'run-'.$index, 'season' => $season]);
        }
        $scores->record('deal', 2, 60, ['run_ref' => 'deal', 'mode' => 'hard', 'season' => 'foreign']);
        $this->container['db']->table('users')->eq('id', 2)->update(['name' => 'Renamed']);
        $this->assertSame('Renamed', $scores->top('arcade', '', 'v2', 'humans', 10)[0]['name']);
        $this->container['db']->table('users')->eq('id', 2)->update(['is_active' => 0]);

        $this->assertSame([], $scores->top('arcade', '', 'v2', 'humans', 10));
        $this->assertNull($scores->best('arcade', 2, '', 'v2'));
        $this->assertSame('Amy', $scores->top('arcade', '', 'v1', 'humans', 10)[0]['name']);
        $this->assertSame('Amy', $scores->top('deal', 'hard', 'foreign', 'humans', 10)[0]['name']);
        $this->assertSame(50, $scores->best('arcade', 2, '', 'v1'));
        $this->assertSame(['v2', 'v3', 'v1'], $scores->seasons('arcade'));
        $this->assertSame(['1', 'foreign'], $scores->seasons('deal'));
    }

    // D1, D2, D4. Kills: dropping finish-time fields or using now instead of finished_at.
    public function testStoresServerScoreAndFinishDetails(): void
    {
        $result = (new ScoreService($this->container, $this->agents))->record('deal', 2, 75, [
            'mode' => 'hard', 'season' => 'v3', 'run_ref' => 'deal-1', 'eligible' => false,
            'finished_at' => 1_800_000_000, 'level' => 'final', 'meta' => ['turns' => 7],
        ]);

        $this->assertSame(['rank' => 0, 'best' => null, 'list' => 'humans', 'season' => 'v3'], $result);
        $row = $this->row('deal-1');
        $this->assertSame('deal', $row['game_slug']);
        $this->assertSame(75, (int) $row['score']);
        $this->assertSame('server', $row['trust']);
        $this->assertSame('hard', $row['mode']);
        $this->assertSame('v3', $row['season']);
        $this->assertSame('humans', $row['list']);
        $this->assertSame(0, (int) $row['eligible']);
        $this->assertSame(1, (int) $row['is_admin']);
        $this->assertSame('Amy', $row['name_snapshot']);
        $this->assertSame(1_800_000_000, (int) $row['created_at']);
        $this->assertSame('final', $row['level']);
        $this->assertSame(['turns' => 7], json_decode($row['meta'], true, flags: JSON_THROW_ON_ERROR));
    }

    // D1, D3, D4. Kills: ignoring the iframe ruleset or omitting defaults and username fallback.
    public function testDefaultsForIframeScores(): void
    {
        $before = time();
        $result = (new ScoreService($this->container, $this->agents))->record('arcade', 3, 0, ['run_ref' => 'arcade-1']);

        $this->assertSame(['rank' => 1, 'best' => 0, 'list' => 'bots', 'season' => 'v2'], $result);
        $row = $this->row('arcade-1');
        $this->assertSame('', $row['mode']);
        $this->assertSame('v2', $row['season']);
        $this->assertSame(1, (int) $row['eligible']);
        $this->assertSame(0, (int) $row['is_admin']);
        $this->assertSame('bot', $row['name_snapshot']);
        $this->assertGreaterThanOrEqual($before, (int) $row['created_at']);
        $this->assertLessThanOrEqual(time(), (int) $row['created_at']);
    }

    // D4. Kills: trusting bots=false for an agent or ignoring a human caller's explicit bots=true.
    public function testCallerCanOnlyMakeTheListStricter(): void
    {
        $scores = new ScoreService($this->container, $this->agents);
        $scores->record('arcade', 3, 10, ['run_ref' => 'agent', 'bots' => false]);
        $scores->record('arcade', 2, 10, ['run_ref' => 'api', 'bots' => true]);

        $this->assertSame('bots', $this->row('agent')['list']);
        $this->assertSame('bots', $this->row('api')['list']);
    }

    // D1. Kills: skipping the run_ref lookup and reaching insert preparation via agent classification.
    public function testRepeatSkipsInsertAndReturnsTheStoredRunResult(): void
    {
        $scores = new ScoreService($this->container, $this->agents);
        $opts = ['run_ref' => 'same', 'mode' => 'hard', 'season' => 'v3', 'finished_at' => null];
        $first = $scores->record('deal', 2, 80, $opts);
        $agents = $this->createMock(AgentFilter::class);
        $agents->expects($this->never())->method('agentIds');
        $retry = new ScoreService($this->container, $agents);

        $this->assertSame($first, $retry->record('deal', 2, 80, $opts));
        $this->assertSame($first, $retry->record('deal', 3, 10, $opts));
        $this->assertSame(1, $this->container['db']->table('lanparty_scores')->count());
        $row = $this->row('same');
        $this->assertSame(80, (int) $row['score']);
        $this->assertNull($row['meta']);
    }

    // D1, D4. Kills: replaying a cached rank or ranking the retry's user or board instead of the stored run.
    public function testRepeatRebuildsRankForTheStoredRunAfterStandingsChange(): void
    {
        $scores = new ScoreService($this->container, $this->agents);
        $opts = ['mode' => 'hard', 'season' => 'v3'];
        $first = $scores->record('deal', 2, 80, $opts + ['run_ref' => 'same']);
        $scores->record('deal', 1, 20, $opts + ['run_ref' => 'other']);
        $scores->record('deal', 2, 30, $opts + ['run_ref' => 'better']);
        $retry = new ScoreService($this->container, $this->agents);

        $this->assertSame(['rank' => 1, 'best' => 80, 'list' => 'humans', 'season' => 'v3'], $first);
        $this->assertSame(
            ['rank' => 2, 'best' => 30, 'list' => 'humans', 'season' => 'v3'],
            $retry->record('deal', 3, 99, ['run_ref' => 'same', 'mode' => 'easy', 'season' => 'v4', 'bots' => true])
        );
        $this->assertSame(3, $this->container['db']->table('lanparty_scores')->count());
        $this->assertSame(80, (int) $this->row('same')['score']);
    }

    /**
     * D1, D2. Kills: skipping level or meta validation, or coercing a string finish timestamp.
     * @dataProvider invalidServerFields
     */
    #[DataProvider('invalidServerFields')]
    public function testRejectsInvalidServerFields(array $opts, string $message): void
    {
        $scores = new ScoreService($this->container, $this->agents);

        try {
            $scores->record('arcade', 2, 10, ['run_ref' => 'invalid'] + $opts);
            $this->fail('Expected invalid server fields to be rejected.');
        } catch (ScoreRejected $e) {
            $this->assertSame('bad_request', $e->code);
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame(0, $this->container['db']->table('lanparty_scores')->count());
    }

    public static function invalidServerFields(): array
    {
        return [
            'invalid level characters' => [['level' => 'bad level'], 'Invalid level.'],
            'non-string level' => [['level' => 123], 'Invalid level.'],
            'oversize meta' => [['meta' => str_repeat('x', ScoreModel::META_MAX - 1)], 'Meta must be at most 1 KB.'],
            'invalid JSON' => [['meta' => "\xFF"], 'Meta must be JSON.'],
            'non-integer timestamp' => [['finished_at' => '1800000000'], 'Invalid finished_at.'],
        ];
    }

    // D1. Kills: treating the unique-key race as a failed write or returning the loser's data.
    public function testDuplicateBetweenLookupAndInsertReturnsWinningResult(): void
    {
        $winner = new ScoreService($this->container, $this->agents);
        $opts = ['run_ref' => 'contended'];
        $agents = $this->createMock(AgentFilter::class);
        $agents->expects($this->once())->method('agentIds')->with([2])->willReturnCallback(
            function () use ($winner, $opts) {
                $winner->record('arcade', 2, 70, $opts + ['bots' => true]);
                return [];
            }
        );

        $result = (new ScoreService($this->container, $agents))->record('arcade', 2, 90, $opts);

        $this->assertSame(['rank' => 1, 'best' => 70, 'list' => 'bots', 'season' => 'v2'], $result);
        $this->assertSame(1, $this->container['db']->table('lanparty_scores')->count());
        $this->assertFalse($this->container['db']->getConnection()->inTransaction());
    }

    // D1, D3. Kills: accepting missing run keys, defaulting a launch-out season, or omitting manifest checks.
    public function testRejectsInvalidWrites(): void
    {
        $scores = new ScoreService($this->container, $this->agents);
        foreach ([
            ['arcade', 10, [], 'run_ref required'],
            ['arcade', 10, ['run_ref' => ''], 'run_ref required'],
            ['deal', 10, ['run_ref' => 'deal', 'mode' => 'hard'], 'season required'],
            ['unknown', 10, ['run_ref' => 'unknown'], null],
            ['arcade', 101, ['run_ref' => 'above-max'], null],
            ['deal', 10, ['run_ref' => 'mode', 'season' => 'v3', 'mode' => 'other'], null],
        ] as [$game, $score, $opts, $message]) {
            try {
                $scores->record($game, 2, $score, $opts);
                $this->fail('Expected to reject '.json_encode([$game, $score, $opts]));
            } catch (ScoreRejected $e) {
                $this->assertSame('bad_request', $e->code);
                if ($message !== null) {
                    $this->assertSame($message, $e->getMessage());
                }
            }
        }

        $this->assertSame(0, $this->container['db']->table('lanparty_scores')->count());
    }

    // D1, D9. Server writes may be negative (Street Deal runs that finish in debt); the bridge still refuses them.
    // Kills: keeping the `< 0` refusal on record(), or ranking negatives above zero on a high board.
    public function testServerWritesAcceptNegativeScoresAndRankThemBelowZero(): void
    {
        $users = new UserModel($this->container);
        $users->create(['username' => 'cid', 'role' => Role::APP_USER]);
        $scores = new ScoreService($this->container, $this->agents);

        $this->assertSame(
            ['rank' => 1, 'best' => -20, 'list' => 'humans', 'season' => 'v2'],
            $scores->record('arcade', 2, -20, ['run_ref' => 'debt-deep'])
        );
        $this->assertSame(
            ['rank' => 1, 'best' => -5, 'list' => 'humans', 'season' => 'v2'],
            $scores->record('arcade', 1, -5, ['run_ref' => 'debt-small'])
        );
        $cid = (int) $this->container['db']->table('users')->eq('username', 'cid')->findOneColumn('id');
        $scores->record('arcade', $cid, 0, ['run_ref' => 'broke-even']);

        $this->assertSame(-20, (int) $this->row('debt-deep')['score']);
        $this->assertSame([0, -5, -20], array_map(
            static fn (array $row): int => (int) $row['score'],
            $scores->top('arcade', '', 'v2', 'humans', 10)
        ));
    }

    // D1, D4. Kills: ranking across board keys, counting multiple rows per player or counting ineligible rows.
    public function testRanksPlayerBestAmongEligibleScoresInTheSameBoard(): void
    {
        $scores = new ScoreService($this->container, $this->agents);
        $board = ['mode' => 'hard', 'season' => 'v3'];
        $scores->record('deal', 1, 10, $board + ['run_ref' => 'first', 'finished_at' => 100]);
        $scores->record('deal', 1, 10, $board + ['run_ref' => 'first-again', 'finished_at' => 101]);
        $scores->record('deal', 3, 1, $board + ['run_ref' => 'bot']);
        $scores->record('deal', 2, 1, $board + ['run_ref' => 'ineligible', 'eligible' => false]);
        $scores->record('deal', 2, 1, ['run_ref' => 'other-mode', 'mode' => 'easy', 'season' => 'v3']);
        $scores->record('deal', 2, 1, ['run_ref' => 'past-season', 'mode' => 'hard', 'season' => 'v2']);
        $scores->record('deal', 2, 10, $board + ['run_ref' => 'tie', 'finished_at' => 102]);

        $this->assertSame(
            ['rank' => 2, 'best' => 10, 'list' => 'humans', 'season' => 'v3'],
            $scores->record('deal', 2, 20, $board + ['run_ref' => 'worse'])
        );
        $this->assertSame(101, $scores->record('unbounded', 2, 101, ['run_ref' => 'first'])['best']);
    }

    public function testFailedPublicationRollsBackTheServerRunAndSkipsIneligibleRuns(): void
    {
        $c = $this->container;
        $pdo = $c['db']->getConnection();
        $c['lanpartySharedBoard'] = new class($pdo) {
            public function __construct(private PDO $pdo) {}
            public function record(array $row): void
            {
                if (!$this->pdo->inTransaction()) {
                    throw new LogicException('Publication escaped the score transaction');
                }
                throw new RuntimeException('Outbox write failed');
            }
        };
        $scores = new ScoreService($c,$this->agents);
        $scores->record('arcade',2,1,['run_ref'=>'private']);
        $this->assertSame(1,(int) $this->row('private')['score']);
        try {
            $scores->record('shared',2,2,['run_ref'=>'atomic']);
            $this->fail('Publication must run before commit');
        } catch (RuntimeException $error) {
            $this->assertSame('Outbox write failed',$error->getMessage());
        }
        $this->assertFalse($pdo->inTransaction());
        $this->assertFalse($c['db']->table('lanparty_scores')->eq('run_ref','atomic')->exists());
        $scores->record('shared',2,3,['run_ref'=>'ineligible','eligible'=>false]);
        $this->assertSame(0,(int) $this->row('ineligible')['eligible']);
        unset($c['lanpartySharedBoard']);
    }
}
