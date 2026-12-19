<?php
require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Route;
use KanboardTests\units\Base;
use Kanboard\Plugin\LanParty\Model\ScoreService;
use Kanboard\Plugin\LanParty\Plugin;

// Route strings are frozen: the game bridge calls them by path.
class RoutesTest extends Base
{
    // D1. Kills: omitting or renaming the score service registration.
    public function testScoreServiceContainerKey(): void
    {
        (new Plugin($this->container))->initialize();
        $this->assertInstanceOf(ScoreService::class, $this->container['lanpartyScores']);
    }

    // Kills: renaming a frozen route, or wiring it to the wrong controller action.
    public function testJsonEndpointRoutes(): void
    {
        $route = $this->container['route'];
        $route->enable();
        (new Plugin($this->container))->initialize();

        $expected = [
            'lanparty/social' => ['LanPartySocialController', 'index'],
            'lanparty/social/update' => ['LanPartySocialController', 'update'],
            'lanparty/room' => ['LanPartyRoomController', 'index'],
            'lanparty/room/update' => ['LanPartyRoomController', 'update'],
            'lanparty/sync/arcade' => ['LanPartySyncController', 'index'],
            'lanparty/sync/update' => ['LanPartySyncController', 'update'],
            'lanparty/identity' => ['LanPartyIdentityController', 'index'],
            'lanparty/identity/update' => ['LanPartyIdentityController', 'update'],
            'lanparty/federation/v1/exchange' => ['LanPartyPeerController', 'exchange'],
            'lanparty/score' => ['ScoreController', 'submit'],
            'lanparty/scores/arcade' => ['ScoreController', 'board'],
            'lanparty/save' => ['SaveController', 'save'],
            'lanparty/load/arcade' => ['SaveController', 'load'],
        ];
        foreach ($expected as $path => [$controller, $action]) {
            $this->assertSame(['controller' => $controller, 'action' => $action, 'plugin' => 'LanParty'], $route->findRoute($path), $path);
        }
        $this->assertSame('lanparty/scores/arcade', $route->findUrl('ScoreController', 'board', ['slug' => 'arcade'], 'LanParty'));
        $this->assertSame('lanparty/load/arcade', $route->findUrl('SaveController', 'load', ['slug' => 'arcade'], 'LanParty'));
    }

    public function testModerationConfirmationRoute(): void
    {
        $route = $this->container['route'];
        $route->enable();
        (new Plugin($this->container))->initialize();
        $this->assertSame(
            ['controller' => 'ModerationController', 'action' => 'confirmRemove', 'plugin' => 'LanParty'],
            $route->findRoute('lanparty/moderation/confirm')
        );
    }

    // D5. Kills: dropping the literal route or registering it after the bridge route.
    public function testScoresHubIsRegisteredBeforeTheBridge(): void
    {
        $paths = [];
        $route = (new Route($this->container))->enable();
        $recorder = $this->createMock(Route::class);
        $recorder->method('addRoute')->willReturnCallback(function (string $path, ...$target) use (&$paths, $route) {
            $paths[] = $path;
            return $route->addRoute($path, ...$target);
        });
        $this->container['route'] = $recorder;
        (new Plugin($this->container))->initialize();

        $this->assertSame(['controller' => 'ScoresController', 'action' => 'index', 'plugin' => 'LanParty'], $route->findRoute('lanparty/scores'));
        $this->assertLessThan(array_search('lanparty/scores/:slug', $paths, true), array_search('lanparty/scores', $paths, true));
    }
}
