<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\LanParty\Controller\ModerationController;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\ScoreModel;
use Kanboard\Plugin\LanParty\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;

// Settings → LAN Party: admins remove a player's scores, reset the current season, and manage events.
class ModerationControllerTest extends Base
{
    use EndpointHarness;

    private string $redirect = '';

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        $this->setUpEndpoints();
        (new UserModel($this->container))->create(['username' => 'bo', 'name' => 'Bo', 'role' => Role::APP_USER]); // 3
        $this->container['userSession']->initialize($this->container['userModel']->getById(1)); // admin

        $games = $this->container['gameRegistry']->all();
        $games['arcade']['scoring']['ruleset'] = 'v2';
        $registry = $this->createMock(GameRegistry::class);
        $registry->method('all')->willReturn($games);
        $registry->method('get')->willReturnCallback(fn ($slug) => $games[$slug] ?? null);
        unset($this->container['gameRegistry']);
        $this->container['gameRegistry'] = $registry;

        foreach ([
            [2, 'arcade', 1000, 'v2', 'humans', 'classic'],
            [2, 'arcade', 900, 'v2', 'bots', 'hard'],
            [2, 'arcade', 800, '1', 'humans', 'classic'],
            [2, 'arcade', 700, '1', 'bots', 'hard'],
            [3, 'arcade', 50, 'v2', 'humans', 'classic'],
            [2, 'pop', 10, 'v2', 'humans', 'classic'],
            [2, 'pop', 5, '1', 'humans', 'classic'],
        ] as [$uid, $slug, $score, $season, $list, $mode]) {
            $this->container['db']->table(ScoreModel::TABLE)->insert([
                'game_slug' => $slug, 'user_id' => $uid, 'score' => $score, 'created_at' => time(),
                'season' => $season, 'list' => $list, 'mode' => $mode,
            ]);
        }
    }

    private function storedScores(): array
    {
        return array_map('intval', $this->container['db']->table(ScoreModel::TABLE)->desc('score')->findAllByColumn('score'));
    }

    private function remove(array $post, string $method = 'POST'): void
    {
        $post += ['csrf_token' => $this->container['token']->getCSRFToken(), 'confirmed' => '1'];
        $this->container['request'] = new \Kanboard\Core\Http\Request($this->container, ['REQUEST_METHOD' => $method], [], array_filter($post, fn ($v) => $v !== null), [], []);
        $this->redirect = '';
        $resp = $this->createMock(Response::class);
        $resp->method('redirect')->willReturnCallback(function ($url) { $this->redirect = (string) $url; });
        $this->container['response'] = $resp;
        (new ModerationController($this->container))->remove();
    }

    // Kills: routing the page or the action anywhere else.
    public function testRoutes(): void
    {
        $route = $this->container['route'];
        $route->enable();
        (new Plugin($this->container))->initialize();
        $this->assertSame(['controller' => 'ModerationController', 'action' => 'index', 'plugin' => 'LanParty'], $route->findRoute('lanparty/moderation'));
        $this->assertSame(['controller' => 'ModerationController', 'action' => 'remove', 'plugin' => 'LanParty'], $route->findRoute('lanparty/moderation/remove'));
        $this->assertSame(['controller' => 'ModerationController', 'action' => 'saveEvent', 'plugin' => 'LanParty'], $route->findRoute('lanparty/moderation/event/save'));
        $this->assertSame(['controller' => 'ModerationController', 'action' => 'endEvent', 'plugin' => 'LanParty'], $route->findRoute('lanparty/moderation/event/end'));
    }

    // Kills: a missing or too-wide ACL entry (any signed-in player could wipe boards).
    public function testOnlyAdminsMayModerate(): void
    {
        $acl = $this->container['applicationAuthorization'];
        foreach (['index', 'confirmRemove', 'remove', 'saveEvent', 'endEvent'] as $action) {
            $this->assertFalse($acl->isAllowed('ModerationController', $action, Role::APP_USER), $action);
            $this->assertFalse($acl->isAllowed('ModerationController', $action, Role::APP_MANAGER), $action);
            $this->assertTrue($acl->isAllowed('ModerationController', $action, Role::APP_ADMIN), $action);
        }
    }

    // Kills: no Settings sidebar entry for the page.
    public function testConfigSidebarLinksThePage(): void
    {
        $html = $this->container['template']->render('LanParty:config/sidebar', []);
        $this->assertStringContainsString('controller=ModerationController&amp;action=index&amp;plugin=LanParty', $html);
        $this->assertContains(['template' => 'LanParty:config/sidebar'], $this->container['hook']->getListeners('template:config:sidebar'));
    }

    // Kills: the first step posting directly to removal, or losing a game or player option.
    public function testIndexShowsTheConfirmationForm(): void
    {
        $this->get([]);
        $html = '';
        $resp = $this->createMock(Response::class);
        $resp->method('html')->willReturnCallback(function ($out) use (&$html) { $html = (string) $out; });
        $this->container['response'] = $resp;
        (new ModerationController($this->container))->index();
        $this->assertMatchesRegularExpression('/name="csrf_token" value="[0-9a-f]+"/', $html);
        $this->assertStringContainsString('<option value="arcade">Arcade</option>', $html);
        $this->assertStringNotContainsString('<option value="saltroad">', $html, 'games without scores are not offered');
        $this->assertStringContainsString('<option value="2">Amy</option>', $html);
        $this->assertStringContainsString('<option value="3">Bo</option>', $html);
        $this->assertStringContainsString('method="get" action="', $html);
        $this->assertStringContainsString('action=confirmRemove', $html);
        $this->assertStringContainsString('Remove scores…', $html);
        $this->assertStringNotContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('name="confirmed"', $html);
        $this->assertStringContainsString('<h3>Events</h3>', $html);
        $this->assertStringContainsString("Reset this season's board", html_entity_decode($html, ENT_QUOTES));
    }

    private function eventPost(string $action, array $values = []): void
    {
        $this->post($values + ['csrf_token' => $this->container['token']->getCSRFToken()]);
        (new ModerationController($this->container))->$action();
    }

    private function eventValues(): array
    {
        return ['title' => str_repeat('界', 60), 'starts_at' => '2024-01-15T09:30',
            'ends_at' => '2099-01-15T10:45:15', 'game_slug' => ''];
    }

    // D3. Kills: interpreting local times as UTC, inserting instead of editing, touching score rows,
    // or letting an already ended event's window expand on a repeated request.
    public function testAdminCreatesEditsAndEndsAnEvent(): void
    {
        $admin = $this->container['userModel']->getById(1);
        $admin['timezone'] = 'America/New_York';
        $this->container['userSession']->initialize($admin);
        $db = $this->container['db'];
        $scores = $db->table(ScoreModel::TABLE)->asc('id')->findAll();
        $this->eventPost('saveEvent', $this->eventValues());

        $event = $db->table('lanparty_events')->findOne();
        $this->assertSame(str_repeat('界', 60), $event['title']);
        $this->assertNull($event['game_slug']);
        $this->assertSame(1, (int) $event['created_by']);
        $this->assertSame(strtotime('2024-01-15 14:30:00 UTC'), (int) $event['starts_at']);
        $this->assertSame(strtotime('2099-01-15 15:45:15 UTC'), (int) $event['ends_at']);

        $this->get(['event_id' => $event['id']]);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->with($this->callback(function (string $html): bool {
            $this->assertStringContainsString('<h3>Events</h3>', $html);
            $this->assertStringContainsString(str_repeat('界', 60), $html);
            $this->assertStringContainsString('value="2024-01-15T09:30:00"', $html);
            $this->assertStringContainsString('value="2099-01-15T10:45:15"', $html);
            return true;
        }));
        $this->container['response'] = $response;
        (new ModerationController($this->container))->index();

        $id = ['event_id' => (string) $event['id']];
        $this->eventPost('saveEvent', $id + ['title' => 'Finals', 'game_slug' => 'arcade'] + $this->eventValues());
        $this->assertSame(1, $db->table('lanparty_events')->count());
        $edited = $db->table('lanparty_events')->eq('id', $event['id'])->findOne();
        $this->assertSame('Finals', $edited['title']);
        $this->assertSame('arcade', $edited['game_slug']);
        $this->assertSame($event['created_at'], $edited['created_at']);

        $before = time();
        $this->eventPost('endEvent', $id);
        $end = (int) $db->table('lanparty_events')->eq('id', $event['id'])->findOne()['ends_at'];
        $this->assertGreaterThanOrEqual($before, $end);
        $this->assertLessThanOrEqual(time(), $end);
        $db->table('lanparty_events')->eq('id', $event['id'])->update(['ends_at' => $end - 10]);
        $this->eventPost('endEvent', $id);
        $this->assertSame($end - 10, (int) $db->table('lanparty_events')->eq('id', $event['id'])->findOne()['ends_at']);
        $this->assertSame($scores, $db->table(ScoreModel::TABLE)->asc('id')->findAll());
    }

    // D3. Kills: accepting an oversized/blank title, invalid window, normalized date, or invalid game slug.
    public function testInvalidEventIsNotSaved(): void
    {
        foreach ([
            ['title' => str_repeat('界', 61)],
            ['title' => ' '],
            ['ends_at' => '2024-01-15T09:30'],
            ['ends_at' => '2024-01-15T09:29'],
            ['starts_at' => '2024-02-30T09:30'],
            ['game_slug' => '../arcade'],
        ] as $invalid) {
            $this->eventPost('saveEvent', $invalid + $this->eventValues());
            $this->assertSame(0, $this->container['db']->table('lanparty_events')->count());
        }
    }

    public static function refusedEventActions(): array
    {
        return [
            'non-admin save' => ['saveEvent', false],
            'non-admin end' => ['endEvent', false],
            'missing CSRF save' => ['saveEvent', true],
            'missing CSRF end' => ['endEvent', true],
        ];
    }

    /**
     * D3. Kills: skipping the admin or CSRF check on either mutation.
     * @dataProvider refusedEventActions
     */
    #[DataProvider('refusedEventActions')]
    public function testEventActionIsForbidden(string $action, bool $admin): void
    {
        $events = $this->container['db']->table('lanparty_events');
        $events->insert(['title' => 'Open', 'starts_at' => time() - 10, 'ends_at' => time() + 60,
            'created_by' => 1, 'created_at' => time()]);
        $before = $events->findAll();
        if (! $admin) {
            $this->container['userSession']->initialize($this->container['userModel']->getById(2));
        }
        $this->expectException(AccessForbiddenException::class);
        try {
            $values = $action === 'endEvent' ? ['event_id' => (string) $before[0]['id']] : $this->eventValues();
            $this->eventPost($action, $admin ? ['csrf_token' => null] + $values : $values);
        } finally {
            $this->assertSame($before, $events->findAll());
        }
    }

    // D1, D3, D4. Kills: filtering removal to the current season or one list, or removing other players or games.
    public function testRemovesOnePlayersScoresForOneGame(): void
    {
        $before = $this->storedScores();
        $count = (new ScoreModel($this->container))->countForRemoval('arcade', 2);
        $this->assertSame($before, $this->storedScores());
        $this->remove(['game_slug' => 'arcade', 'user_id' => '2']);
        $this->assertSame([50, 10, 5], $this->storedScores());
        $this->assertSame(count($before) - count($this->storedScores()), $count);
        $this->assertStringContainsString('ModerationController', $this->redirect);
    }

    // D1, D3, D4. Kills: omitting the season or game filter, or resetting only one mode or list.
    public function testEmptyPlayerResetsOnlyTheGamesCurrentSeason(): void
    {
        $before = $this->storedScores();
        $count = (new ScoreModel($this->container))->countForRemoval('arcade', null);
        $this->assertSame($before, $this->storedScores());
        $this->remove(['game_slug' => 'arcade', 'user_id' => '', 'confirmation' => 'reset']);
        $this->assertSame([800, 700, 10, 5], $this->storedScores());
        $this->assertSame(count($before) - count($this->storedScores()), $count);
    }

    // D3. Kills: resetting an assumed season when the game's ruleset is unavailable.
    public function testResetLeavesScoresAloneWhenTheGameIsUnavailable(): void
    {
        $before = $this->storedScores();
        $this->assertSame(0, (new ScoreModel($this->container))->countForRemoval('pop', null));
        $this->remove(['game_slug' => 'pop', 'user_id' => '', 'confirmation' => 'reset']);
        $this->assertSame($before, $this->storedScores());
    }

    public static function moderationActions(): array
    {
        return ['reset board' => [''], 'remove player' => ['2']];
    }

    /**
     * Kills: deleting without the explicit confirmation on either action.
     * @dataProvider moderationActions
     */
    #[DataProvider('moderationActions')]
    public function testUnconfirmedRemovalDeletesNothing(string $player): void
    {
        $before = $this->storedScores();
        $this->remove(['game_slug' => 'arcade', 'user_id' => $player, 'confirmed' => null, 'confirmation' => 'reset']);
        $this->assertSame($before, $this->storedScores());
    }

    public function testRemoveRefusesWithoutConfirmation(): void
    {
        $before = $this->storedScores();
        $this->remove(['game_slug' => 'arcade', 'user_id' => '2', 'confirmed' => null, 'confirm' => '1']);
        $this->assertSame($before, $this->storedScores());
    }

    public function testRemoveRefusesGetEvenWithConfirmation(): void
    {
        $before = $this->storedScores();
        $this->remove(['game_slug' => 'arcade', 'user_id' => '2', 'confirm' => '1'], 'GET');
        $this->assertSame($before, $this->storedScores());
    }

    public function testBoardResetRefusesAWrongPhrase(): void
    {
        $before = $this->storedScores();
        foreach ([null, 'Reset', 'delete'] as $phrase) {
            $this->remove(['game_slug' => 'arcade', 'user_id' => '', 'confirmation' => $phrase, 'confirm' => '1']);
            $this->assertSame($before, $this->storedScores());
        }
    }

    public function testConfirmationShowsTheTargetAndCountsTheScoresInScope(): void
    {
        $before = $this->storedScores();
        foreach (['2' => ['Amy', 4], '' => ['everyone', 3]] as $player => [$name, $count]) {
            $this->request(['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
                ['game_slug' => 'arcade', 'user_id' => (string) $player], []);
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('html')->with($this->callback(function (string $html) use ($name, $count): bool {
                $this->assertStringContainsString('Arcade', $html);
                $this->assertStringContainsString($name, $html);
                $this->assertStringContainsString("$count scores", $html);
                $this->assertMatchesRegularExpression('/<form method="post" action="[^"]*action=remove/', $html);
                $this->assertMatchesRegularExpression('/name="csrf_token" value="[0-9a-f]+"/', $html);
                $this->assertStringContainsString('name="confirmed" value="1"', $html);
                $this->assertSame($name === 'everyone', str_contains($html, 'name="confirmation"'));
                return true;
            }));
            $this->container['response'] = $response;
            (new ModerationController($this->container))->confirmRemove();
        }
        $this->assertSame($before, $this->storedScores());
    }

    public function testGetSelectionOffersTheCoreConfirmationModalForTheChosenTarget(): void
    {
        $this->get(['game_slug' => 'arcade', 'user_id' => '2', 'select_target' => '1']);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->with($this->callback(function (string $html): bool {
            $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
            $link = $document->querySelector('[data-tone="danger"] a.js-modal-confirm');
            $this->assertNotNull($link);
            parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
            $this->assertSame('confirmRemove', $query['action']);
            $this->assertSame('arcade', $query['game_slug']);
            $this->assertSame('2', $query['user_id']);
            $this->assertArrayNotHasKey('select_target', $query);
            return true;
        }));
        $this->container['response'] = $response;
        (new ModerationController($this->container))->confirmRemove();
    }

    /**
     * Kills: skipping the CSRF check on either action.
     * @dataProvider moderationActions
     */
    #[DataProvider('moderationActions')]
    public function testModerationWithoutCsrfIsForbidden(string $player): void
    {
        $before = $this->storedScores();
        $this->expectException(AccessForbiddenException::class);
        try {
            $this->remove(['game_slug' => 'arcade', 'user_id' => $player, 'csrf_token' => null]);
        } finally {
            $this->assertSame($before, $this->storedScores());
        }
    }

    /**
     * Kills: relying on the route ACL alone on either action.
     * @dataProvider moderationActions
     */
    #[DataProvider('moderationActions')]
    public function testNonAdminIsForbiddenEvenWhenRoutedDirectly(string $player): void
    {
        $before = $this->storedScores();
        $this->container['userSession']->initialize($this->container['userModel']->getById(2));
        $this->expectException(AccessForbiddenException::class);
        try {
            $this->remove(['game_slug' => 'arcade', 'user_id' => $player]);
        } finally {
            $this->assertSame($before, $this->storedScores());
        }
    }

    // Kills: accepting a malformed game slug (the delete would then run on whatever it matches).
    public function testMalformedGameSlugDeletesNothing(): void
    {
        $before = $this->storedScores();
        $this->remove(['game_slug' => '']);
        $this->remove(['game_slug' => ['arcade']]);
        $this->assertSame($before, $this->storedScores());
    }
}
