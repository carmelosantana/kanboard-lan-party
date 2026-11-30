<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Plugin\LanParty\Model\EventModel;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\ScoreModel;
use Kanboard\Plugin\LanParty\Model\ScoreService;
use KanboardTests\units\Base;

class EventModelTest extends Base
{
    use EndpointHarness;

    // D3, D4. Kills: excluding the start, including the end, skipping eligibility,
    // filtering by season, ranking across games/modes/lists, or keeping repeat runs.
    public function testEventRanksBestEligibleRunsInsideItsWindow(): void
    {
        $this->setUpEndpoints();
        $db = $this->container['db'];
        $registry = $this->createMock(GameRegistry::class);
        $registry->method('get')->with('arcade')->willReturn(['scoring' => ['order' => 'low', 'ruleset' => '2']]);
        $this->container['gameRegistry'] = $registry;
        foreach ([
            [1, 20, 100, []],
            [1, 25, 120, ['season' => '2']],
            [1, 20, 140, ['level' => 'repeat']],
            [2, 20, 110, []],
            [2, 1, 99, []],
            [2, 2, 200, []],
            [2, 3, 130, ['eligible' => 0]],
            [2, 4, 130, ['game_slug' => 'other']],
            [2, 5, 130, ['mode' => 'hard']],
            [2, 6, 130, ['list' => 'bots']],
        ] as [$user, $score, $time, $fields]) {
            $db->table(ScoreModel::TABLE)->insert($fields + [
                'game_slug' => 'arcade', 'user_id' => $user, 'score' => $score, 'created_at' => $time,
            ]);
        }

        $events = new EventModel($this->container);
        $this->assertTrue($events->save(null, 'Arcade weekend', 100, 200, 'arcade', 1));
        $event = $events->all()[0];
        $service = new ScoreService($this->container);
        $this->assertSame([], $service->eventTop($event, 'other', '', 'humans'));
        $rows = $service->eventTop($event, 'arcade', '', 'humans');
        $this->assertSame([1, 2], array_column($rows, 'user_id'));
        $this->assertSame([1, 2], array_column($rows, 'rank'));
        $this->assertSame([20, 20], array_column($rows, 'score'));
        $this->assertSame([100, 110], array_column($rows, 'date'));
        $this->assertSame([$rows[0]], $service->eventTop($event, 'arcade', '', 'humans', 1));
        $this->assertSame([6], array_column($service->eventTop($event, 'arcade', '', 'bots'), 'score'));
    }
}
