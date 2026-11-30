<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\LanParty\Controller\ScoreController;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\RunModel;

// Each test names the ScoreController mutation it kills.
class ScoreControllerTest extends Base
{
    use EndpointHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEndpoints();
    }

    /** POST with a fresh run token for the signed-in player unless the caller overrides or drops it. */
    private function submit(array $post): array
    {
        $slug = is_string($post['slug'] ?? null) ? $post['slug'] : '';
        if (! array_key_exists('run', $post)) { // issuing one would replace a token the caller passed in
            $post['run'] = (new RunModel($this->container))->issue(2, $slug);
        }
        $this->post($post);
        (new ScoreController($this->container))->submit();
        return $this->captured;
    }

    private function board(array $get): array
    {
        $this->get($get);
        (new ScoreController($this->container))->board();
        return $this->captured;
    }

    private function rows(): int
    {
        return $this->container['db']->table('lanparty_scores')->count();
    }

    // Kills: not casting the form string to int (the model rejects "640"), or dropping rank/best.
    public function testSubmitReturnsRankAndBest(): void
    {
        $out = $this->submit(['slug' => 'arcade', 'score' => '640', 'level' => 'l-2', 'seed' => '', 'meta' => '{"combo":3}']);
        $this->assertSame(200, $out['status']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $out['data']['run'] ?? '', 'the next run token');
        unset($out['data']['run']);
        $this->assertSame(['accepted' => true, 'rank' => 1, 'best' => 640], $out['data']);
        $row = $this->container['db']->table('lanparty_scores')->findOne();
        $this->assertSame(2, (int) $row['user_id']);
        $this->assertSame('l-2', $row['level']);
        $this->assertNull($row['seed'], 'an empty seed is stored as null');
        $this->assertSame('{"combo":3}', $row['meta']);
    }

    private function useScoringModes(): void
    {
        $registry = $this->createMock(GameRegistry::class);
        $registry->method('get')->with('arcade')->willReturn([
            'slug' => 'arcade',
            'scoring' => [
                'max' => 1000,
                'ruleset' => 'v2',
                'modes' => [['id' => 'easy', 'label' => 'Easy'], ['id' => 'hard', 'label' => 'Hard']],
            ],
        ]);
        $this->container['gameRegistry'] = $registry;
    }

    // D3. Kills: dropping the form's mode or storing the default despite an explicit choice.
    public function testSubmitStoresTheRequestedMode(): void
    {
        $this->useScoringModes();
        $db = $this->container['db'];
        $db->table('lanparty_scores')->insert([
            'game_slug' => 'arcade', 'user_id' => 2, 'mode' => 'easy', 'season' => 'v2',
            'score' => 900, 'created_at' => time() - 60,
        ]);
        $out = $this->submit(['slug' => 'arcade', 'score' => '640', 'mode' => 'hard']);
        $this->assertSame(200, $out['status']);
        $this->assertSame('hard', $db->table('lanparty_scores')->eq('score', 640)->findOneColumn('mode'));
        $this->assertSame(640, $out['data']['best']);
        $this->assertSame(1, $out['data']['rank']);
    }

    // D2, D3, D4. Kills: returning trust or is_admin to the game, or including another mode, season or list.
    public function testBoardReturnsTheFrozenShapeFromTheDefaultBoard(): void
    {
        $this->useScoringModes();
        $now = time();
        foreach ([
            ['score' => 30, 'level' => 'home', 'trust' => 'server', 'is_admin' => 1],
            ['score' => 90, 'mode' => 'hard'],
            ['score' => 80, 'season' => '1'],
            ['score' => 70, 'list' => 'bots'],
        ] as $row) {
            $this->container['db']->table('lanparty_scores')->insert($row + [
                'game_slug' => 'arcade', 'user_id' => 2, 'created_at' => $now,
                'mode' => 'easy', 'season' => 'v2', 'list' => 'humans',
            ]);
        }

        $out = $this->board(['slug' => 'arcade', 'period' => 'week']);
        $this->assertSame(200, $out['status']);
        $this->assertSame(['rows' => [
            ['rank' => 1, 'user_id' => 2, 'name' => 'Amy', 'score' => 30, 'level' => 'home', 'date' => $now],
        ]], $out['data']);
    }

    // D3. Kills: accepting an unknown mode, consuming its run token, or failing to default an omitted mode.
    public function testUnknownModeIsBadRequestAndCanBeRetriedWithDefaultMode(): void
    {
        $this->useScoringModes();
        $run = (new RunModel($this->container))->issue(2, 'arcade');
        $post = ['slug' => 'arcade', 'score' => '640', 'run' => $run];
        $this->submit($post + ['mode' => 'unknown']);
        $this->assertError('bad_request', 400);
        $this->assertSame(0, $this->rows());

        $out = $this->submit($post);
        $this->assertSame(200, $out['status']);
        $this->assertSame('easy', $this->container['db']->table('lanparty_scores')->findOneColumn('mode'));
    }

    // Kills: skipping checkReusableCSRFParam on submit.
    public function testSubmitWithoutCsrfIsForbidden(): void
    {
        $this->expectException(AccessForbiddenException::class);
        try {
            $this->submit(['slug' => 'arcade', 'score' => '1', 'csrf_token' => null]);
        } finally {
            $this->assertSame(0, $this->rows());
        }
    }

    // Kills: accepting a score with no run token, or one already used (the max-score-without-playing finding).
    public function testSubmitWithoutAValidRunTokenIsForbidden(): void
    {
        $this->submit(['slug' => 'arcade', 'score' => '1000', 'run' => null]);
        $this->assertError('forbidden', 403);
        $run = (new RunModel($this->container))->issue(2, 'arcade');
        $this->submit(['slug' => 'arcade', 'score' => '10', 'run' => $run]);
        $this->assertSame(200, $this->captured['status']);
        $this->submit(['slug' => 'arcade', 'score' => '1000', 'run' => $run]);
        $this->assertError('forbidden', 403);
        $this->assertSame(1, $this->rows());
    }

    // Kills: submitting to a game the registry does not list (unknown or disabled) instead of 404.
    public function testSubmitToUnknownOrDisabledGameIs404(): void
    {
        $this->submit(['slug' => 'nosuch', 'score' => '1']);
        $this->assertError('missing', 404);
        $this->container['gameRegistry']->setEnabled('arcade', false);
        $this->submit(['slug' => 'arcade', 'score' => '1']);
        $this->assertError('missing', 404);
        $this->assertSame(0, $this->rows());
    }

    public function testSubmitToLaunchOutGameIs404(): void
    {
        require_once __DIR__.'/fixtures/games/Launchy/Controller/PlayController.php';
        $this->container['lanpartyGames'] = array_merge($this->container['lanpartyGames'], [
            ['plugin' => 'Launchy', 'path' => __DIR__.'/fixtures/games/Launchy/Games/launchy'],
        ]);
        $this->assertNotNull($this->container['gameRegistry']->get('launchy'));

        $this->submit(['slug' => 'launchy', 'score' => '1', 'run' => null]);
        $this->assertError('missing', 404);
        $this->assertSame(0, $this->rows());
    }

    // Kills: a status map that sends rate_limited as anything but 429.
    public function testSecondQuickSubmitIsRateLimited(): void
    {
        $this->submit(['slug' => 'arcade', 'score' => '10']);
        $this->submit(['slug' => 'arcade', 'score' => '20']);
        $this->assertError('rate_limited', 429);
        $this->assertSame(1, $this->rows());
    }

    // Kills: a lenient cast ((int) "12abc" = 12, (int) "1.5" = 1) instead of the strict digits pattern.
    public function testNonIntegerScoreIsBadRequest(): void
    {
        foreach (['12abc', '1.5', '', ' 7'] as $score) {
            $this->submit(['slug' => 'arcade', 'score' => $score]);
            $this->assertError('bad_request', 400);
        }
        $this->assertSame(0, $this->rows());
    }

    // Kills: ignoring invalid meta JSON (or storing it as a string) instead of 400.
    public function testInvalidMetaIsBadRequest(): void
    {
        $this->submit(['slug' => 'arcade', 'score' => '5', 'meta' => '{nope']);
        $this->assertError('bad_request', 400);
        $this->assertSame(0, $this->rows());
    }

    // Kills: a game without scoring mapped to anything but 503 unavailable.
    public function testUnscoredGameIsUnavailable(): void
    {
        $this->submit(['slug' => 'saltroad', 'score' => '5']);
        $this->assertError('unavailable', 503);
    }

    // Kills: ignoring period=week (old rows leak in) or not wrapping the board in {rows}.
    public function testBoardForWeekReturnsOnlyRecentRows(): void
    {
        (new \Kanboard\Model\UserModel($this->container))->create(['username' => 'bo', 'name' => 'Bo', 'role' => 'app-user']); // 3
        $db = $this->container['db'];
        $db->table('lanparty_scores')->insert(['game_slug' => 'arcade', 'user_id' => 3, 'score' => 900, 'created_at' => time() - 30 * 86400]);
        $db->table('lanparty_scores')->insert(['game_slug' => 'arcade', 'user_id' => 2, 'score' => 300, 'created_at' => time() - 60]);

        $week = $this->board(['slug' => 'arcade', 'period' => 'week']);
        $this->assertSame(200, $week['status']);
        $this->assertSame([2], array_column($week['data']['rows'], 'user_id'));
        $this->assertSame('Amy', $week['data']['rows'][0]['name']);

        $all = $this->board(['slug' => 'arcade']);
        $this->assertSame([3, 2], array_column($all['data']['rows'], 'user_id'));

        $one = $this->board(['slug' => 'arcade', 'limit' => '1']);
        $this->assertSame([3], array_column($one['data']['rows'], 'user_id'), 'limit is passed through');
    }

    // Kills: answering a board for an unknown or disabled game instead of 404.
    public function testBoardForUnknownGameIs404(): void
    {
        $this->board(['slug' => 'nosuch']);
        $this->assertError('missing', 404);
    }
}
