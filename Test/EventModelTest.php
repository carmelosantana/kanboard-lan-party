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

    // D3. Kills: omitting the default cap, ignoring the supplied limit, or sorting oldest first.
    public function testAdminEventsAreCappedAndNewestFirst(): void
    {
        $this->setUpEndpoints();
        $events = new EventModel($this->container);
        for ($start = 1; $start <= 51; $start++) {
            $this->assertTrue($events->save(null, "Event $start", $start, 100, null, 1));
        }

        $this->assertSame(range(51, 2), array_column($events->all(), 'starts_at'));
        $this->assertSame([51, 50], array_column($events->all(2), 'starts_at'));
    }

    // D3, D5. Kills: omitting either window bound, excluding its boundaries, or ordering by start time.
    public function testOpenOrRecentEventsUseTheWindowAndSortByEndTime(): void
    {
        $this->setUpEndpoints();
        $events = new EventModel($this->container);
        $day = 86400;
        $now = 30 * $day;
        foreach ([
            ['Old', 1, $now - 15 * $day],
            ['At cutoff', 2, $now - 14 * $day],
            ['Recent', 1, $now - 13 * $day],
            ['Just ended', $now - 1, $now],
            ['Open', $now - $day, $now + 1],
            ['Starting now', $now, $now + 2],
            ['Scheduled', $now + 1, $now + 3],
        ] as [$title, $start, $end]) {
            $this->assertTrue($events->save(null, $title, $start, $end, null, 1));
        }

        $this->assertSame(
            ['Starting now', 'Open', 'Just ended', 'Recent', 'At cutoff'],
            array_column($events->openOrRecent($now, 14 * $day, 10), 'title')
        );
    }

    // D5. Kills: dropping the row limit or hardcoding it to the hub's value.
    public function testOpenOrRecentEventsAreCapped(): void
    {
        $this->setUpEndpoints();
        $events = new EventModel($this->container);
        for ($end = 101; $end <= 111; $end++) {
            $this->assertTrue($events->save(null, "Event $end", 99, $end, null, 1));
        }

        $this->assertSame(range(111, 102), array_column($events->openOrRecent(100, 1, 10), 'ends_at'));
        $this->assertSame([111, 110], array_column($events->openOrRecent(100, 1, 2), 'ends_at'));
    }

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
