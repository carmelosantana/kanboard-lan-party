<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Core\Http\Response;
use Kanboard\Plugin\LanParty\Controller\LauncherController;
use Kanboard\Plugin\LanParty\Controller\ScoreController;
use Kanboard\Plugin\LanParty\Controller\ScoresController;
use Kanboard\Plugin\LanParty\Model\EventModel;
use Kanboard\Plugin\LanParty\Plugin;
use KanboardTests\units\Base;

class ScoresControllerTest extends Base
{
    use EndpointHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['route']->enable();
        (new Plugin($this->container))->initialize();
        $this->setUpEndpoints();
    }

    // D5. Kills: an incorrect title, an unscored game, a past season or bot row leaking in, or a request-controlled limit.
    public function testHubDisplaysTheCurrentSeasonTopFiveHumans(): void
    {
        $this->recordSixScores(100, time());
        $scores = $this->container['lanpartyScores'];
        $scores->record('arcade', 2, 901, ['season' => 'old', 'run_ref' => 'past']);
        $scores->record('arcade', 2, 902, ['bots' => true, 'run_ref' => 'bot']);

        $html = $this->render(ScoresController::class, ['limit' => '1', 'season' => 'old', 'list' => 'bots']);

        $this->assertMatchesRegularExpression('/<title>\s*Scores\s*<\/title>/', $html);
        $this->assertStringContainsString('Arcade', $html);
        $this->assertStringNotContainsString('Saltroad', $html);
        $this->assertStringContainsString('plugins/LanParty/Assets/css/lanparty.css', $html);
        $this->assertSame([106, 105, 104, 103, 102], $this->displayedScores($html));
    }

    // D5. Kills: listing disabled games, including through an event scoped to a disabled game.
    public function testDisabledGameIsAbsent(): void
    {
        $now = time();
        (new EventModel($this->container))->save(null, 'Disabled tournament', $now - 60, $now + 60, 'arcade', 1);
        $this->container['gameRegistry']->setEnabled('arcade', false);

        $html = $this->render(ScoresController::class);

        $this->assertStringNotContainsString('Arcade', $html);
        $this->assertStringNotContainsString('Disabled tournament', $html);
    }

    // D5. Kills: dropping open or recent events, showing old or scheduled events, or ranking with top() instead of eventTop().
    public function testHubDisplaysOpenAndRecentlyEndedEventTopFives(): void
    {
        $now = time();
        $day = 86400;
        $events = new EventModel($this->container);
        $events->save(null, 'Open & playing', $now - 60, $now + 60, null, 1);
        $events->save(null, 'Recent tournament', $now - 15 * $day, $now - 13 * $day, 'arcade', 1);
        $events->save(null, 'Old tournament', $now - 17 * $day, $now - 15 * $day, 'arcade', 1);
        $events->save(null, 'Scheduled tournament', $now + 60, $now + 120, 'arcade', 1);
        $this->recordSixScores(200, $now, 'old');
        $this->recordSixScores(300, $now - 14 * $day, 'old');

        $html = $this->render(ScoresController::class, ['limit' => '100']);

        $this->assertStringContainsString('Open &amp; playing', $html);
        $this->assertStringContainsString('Recent tournament', $html);
        $this->assertStringNotContainsString('Old tournament', $html);
        $this->assertStringNotContainsString('Scheduled tournament', $html);
        $this->assertSame([206, 205, 204, 203, 202, 306, 305, 304, 303, 302], $this->displayedScores($html));
    }

    // D5. Kills: dropping the launcher link or pointing it at the iframe bridge.
    public function testLauncherLinksToScoresHub(): void
    {
        $html = $this->render(LauncherController::class);
        $this->assertMatchesRegularExpression('/<a href="\/lanparty\/scores"[^>]*>Scores<\/a>/', $html);
    }

    // D5. Kills: routing a game slug to the HTML hub instead of returning the bridge JSON.
    public function testGameScoresRouteStillReturnsJson(): void
    {
        $this->get([]);
        $route = $this->container['route']->findRoute('lanparty/scores/arcade');
        $this->assertSame('ScoreController', $route['controller']);
        (new ScoreController($this->container))->{$route['action']}();
        $this->assertSame(['data' => ['rows' => []], 'status' => 200], $this->captured);
    }

    private function render(string $controller, array $query = []): string
    {
        $this->get($query);
        $html = '';
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $out) use (&$html) {
            $html = $out;
        });
        $this->container['response'] = $response;
        (new $controller($this->container))->index();
        return $html;
    }

    private function displayedScores(string $html): array
    {
        preg_match_all('/<td class="lp-board-score">(\d+)<\/td>/', $html, $matches);
        return array_map('intval', $matches[1]);
    }

    private function recordSixScores(int $base, int $finishedAt, string $season = '1'): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $score = $base + $i;
            $userId = $this->container['userModel']->create(['username' => "player-$score"]);
            $this->container['lanpartyScores']->record('arcade', (int) $userId, $score, [
                'season' => $season,
                'finished_at' => $finishedAt,
                'run_ref' => "run-$score",
            ]);
        }
    }
}
