<?php
namespace Kanboard\Plugin\LanParty;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\LanParty\Api\LanPartyProcedure;
use Kanboard\Plugin\LanParty\Helper\LanPartyKitHelper;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\PeerStore;
use Kanboard\Plugin\LanParty\Model\PeerDirectory;
use Kanboard\Plugin\LanParty\Model\IdentityLink;
use Kanboard\Plugin\LanParty\Model\SaveSync;
use Kanboard\Plugin\LanParty\Model\PeerDispatcher;
use Kanboard\Plugin\LanParty\Model\PeerTransport;
use Kanboard\Plugin\LanParty\Model\PeerOutbox;
use Kanboard\Plugin\LanParty\Model\ScoreService;

use Kanboard\Plugin\LanParty\Model\{SharedBoard, PeerReads, Friendship, ActivityInbox, RoomService, GameAdapter};
use Kanboard\Plugin\Presence\Model\PresenceSettings;

class Plugin extends Base
{
    /** The Harbor whose media module the launcher's markup follows at runtime. */
    public const HARBOR_MIN = '2.1.0';

    public function initialize(): void
    {
        $this->helper->register('lanpartyKit', LanPartyKitHelper::class);
        // Harbor asks at app.bootstrap, after routing.
        $this->hook->on('kit:modules', function (string $controller, ?string $plugin): array {
            if (strcasecmp((string) $plugin, 'LanParty') !== 0) {
                return [];
            }
            $action = strtolower($this->router->getAction());
            if (strcasecmp($controller, 'ModerationController') === 0 && in_array($action, ['index', 'confirmremove'], true)) {
                return ['settings'];
            }
            if (strcasecmp($controller, 'LauncherController') === 0 && in_array($action, ['index', 'game'], true)) {
                return $this->helper->lanpartyKit->harbor() ? ['media'] : ['float'];
            }
            return [];
        });

        $this->container['gameRegistry'] = function ($c) {
            return new GameRegistry($c);
        };

        $this->container['lanpartyCopy'] = fn () => require __DIR__.'/Locale/en_US/federation.php';
        $this->container['lanpartyScores'] = fn ($c) => new ScoreService($c);

        if (isset($this->container['api'])) {
            // Named one by one: withObject() would also answer for the constructor and anything added later.
            $procedure = new LanPartyProcedure($this->container);
            foreach (LanPartyProcedure::METHODS as $method) {
                $this->api->getProcedureHandler()->withClassAndMethod($method, $procedure, $method);
            }
        }

        $ownGames = array_map(
            fn (string $path) => ['plugin' => 'LanParty', 'path' => $path],
            glob(__DIR__.'/Games/*', GLOB_ONLYDIR) ?: []
        );
        $this->container['lanpartyGames'] = array_merge($this->container['lanpartyGames'] ?? [], $ownGames);

        // Launcher pages (lanparty.css and the fallback are attached by LauncherController itself, so they load only there).
        $this->route->addRoute('lanparty', 'LauncherController', 'index', 'LanParty');
        $this->route->addRoute('lanparty/game/:slug', 'LauncherController', 'game', 'LanParty');
        $this->route->addRoute('lanparty/scores', 'ScoresController', 'index', 'LanParty');
        $this->hook->on('template:header:dropdown', ['template' => 'LanParty:header/dropdown']);
        $this->hook->on('template:dashboard:sidebar', ['template' => 'LanParty:dashboard/sidebar']);
        // Harbor's launcher and command palette list the arcade from this entry.
        $this->hook->on('kit:apps', static fn (): array => [[
            'id' => 'lanparty.launcher',
            'label' => t('LAN Party'),
            'icon' => 'gamepad',
            'route' => ['LauncherController', 'index', 'plugin' => 'LanParty'],
            'keywords' => ['games', 'arcade', 'play', 'high scores', 'leaderboard'],
        ]]);

        $this->container['lanpartyPeers'] = fn ($c) => new PeerStore($c['db']->getConnection());
        $this->container['lanpartyTransport'] = fn () => new PeerTransport((string) getenv('LANPARTY_ORIGIN'));
        $this->container['lanpartyOutbox'] = fn ($c) => new PeerOutbox($c['lanpartyPeers']);
        $this->container['lanpartyDirectory'] = fn ($c) => new PeerDirectory(
            $c['lanpartyPeers'], (string) getenv('LANPARTY_ORIGIN'), $c['lanpartyTransport'], fn () => $c['gameRegistry']->all(),
            fn ($peer,$slug) => $slug === null ? self::refreshRooms($c,$peer) : $c['lanpartyRooms']->invalidateMapping($peer,$slug)
        );
        $this->route->addRoute('lanparty/peers', 'LanPartyPeersController', 'index', 'LanParty');
        $this->route->addRoute('lanparty/peers/update', 'LanPartyPeersController', 'update', 'LanParty');
        $this->applicationAccessMap->add('LanPartyPeersController', '*', Role::APP_ADMIN);
        $this->container['lanpartyIdentity'] = fn ($c) => new IdentityLink($c['lanpartyPeers'], $c['lanpartyDirectory']);
        // Base::on drops the event, including the authentication provider.
        $this->dispatcher->addListener('auth.success', fn ($event) => IdentityLink::onSignIn($this->container, $event));
        $this->route->addRoute('lanparty/identity', 'LanPartyIdentityController', 'index', 'LanParty');
        $this->route->addRoute('lanparty/identity/update', 'LanPartyIdentityController', 'update', 'LanParty');
        $this->container['lanpartySync'] = fn ($c) => new SaveSync(
            $c['lanpartyPeers'], $c['lanpartyDirectory'], $c['lanpartyIdentity']
        );
        $this->route->addRoute('lanparty/sync/update', 'LanPartySyncController', 'update', 'LanParty');
        $this->route->addRoute('lanparty/sync/:slug', 'LanPartySyncController', 'index', 'LanParty');
        $this->container['lanpartyPeerReads'] = fn () => new PeerReads(CACHE_DIR.'/lanparty');
        $this->container['lanpartySharedBoard'] = fn ($c) => new SharedBoard($c);
        $this->container['lanpartyFriends'] = fn ($c) => new Friendship($c['lanpartyPeers'], $c['lanpartyDirectory']);
        $this->container['lanpartyRooms'] = fn ($c) => new RoomService(
            $c['lanpartyPeers'], $c['lanpartyDirectory'], $c['lanpartyFriends']->generation(...),
            static function ($slug) use ($c) {
                $adapter = $c['lanpartyAdapters'][$slug] ?? null;
                return $adapter instanceof GameAdapter && $c['gameRegistry']->get($slug) ? $adapter : null;
            },
            null, fn ($id) => $c['lanpartyInbox']->cancelRoom($id)
        );
        $this->container['lanpartyInbox'] = fn ($c) => new ActivityInbox(
            $c['lanpartyPeers'], $c['lanpartyDirectory'], $c['lanpartyFriends'], $c['lanpartyRooms'],
            fn ($slug) => $c['gameRegistry']->get($slug),
            fn ($user) => class_exists(PresenceSettings::class) && (new PresenceSettings($c))->isHidden($user)
        );
        $this->route->addRoute('lanparty/social', 'LanPartySocialController', 'index', 'LanParty');
        $this->route->addRoute('lanparty/social/update', 'LanPartySocialController', 'update', 'LanParty');
        $this->route->addRoute('lanparty/room', 'LanPartyRoomController', 'index', 'LanParty');
        $this->route->addRoute('lanparty/room/update', 'LanPartyRoomController', 'update', 'LanParty');
        $this->container['lanpartyDispatcher'] = function ($c) {
            $dispatcher = new PeerDispatcher($c['lanpartyPeers'], (string) getenv('LANPARTY_ORIGIN'));
            $c['lanpartyDirectory']->register($dispatcher);
            $c['lanpartyIdentity']->register($dispatcher);
            $c['lanpartySync']->register($dispatcher);
            $c['lanpartySharedBoard']->register($dispatcher);
            $c['lanpartyFriends']->register($dispatcher);
            $c['lanpartyRooms']->register($dispatcher);
            $c['lanpartyInbox']->register($dispatcher);
            return $dispatcher;
        };
        $this->route->addRoute('lanparty/federation/v1/exchange', 'LanPartyPeerController', 'exchange', 'LanParty');
        $this->applicationAccessMap->add('LanPartyPeerController', 'exchange', Role::APP_PUBLIC);

        $this->on('app.bootstrap', static function ($c) {
            if (getenv('LANPARTY_ORIGIN') && strcasecmp($c['router']->getController(), 'UserStatusController') === 0) {
                register_shutdown_function(static fn () => self::refreshRooms($c,null));
            }
            if (!getenv('LANPARTY_ORIGIN') || strcasecmp($c['router']->getController(), 'LauncherController') !== 0
                || strcasecmp((string) $c['router']->getPlugin(), 'LanParty') !== 0 || !$c['userSession']->getId()) {
                return;
            }
            register_shutdown_function(static function () use ($c) {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                $c['lanpartyOutbox']->onActivity($c['lanpartyTransport'], time());
            });
        });

        // JSON endpoints for the game bridge (frozen paths).
        $this->route->addRoute('lanparty/score', 'ScoreController', 'submit', 'LanParty');
        $this->route->addRoute('lanparty/scores/:slug', 'ScoreController', 'board', 'LanParty');
        $this->route->addRoute('lanparty/save', 'SaveController', 'save', 'LanParty');
        $this->route->addRoute('lanparty/load/:slug', 'SaveController', 'load', 'LanParty');

        // Settings → LAN Party: score moderation and event management.
        $this->route->addRoute('lanparty/moderation', 'ModerationController', 'index', 'LanParty');
        $this->route->addRoute('lanparty/moderation/confirm', 'ModerationController', 'confirmRemove', 'LanParty');
        $this->route->addRoute('lanparty/moderation/remove', 'ModerationController', 'remove', 'LanParty');
        $this->route->addRoute('lanparty/moderation/event/save', 'ModerationController', 'saveEvent', 'LanParty');
        $this->route->addRoute('lanparty/moderation/event/end', 'ModerationController', 'endEvent', 'LanParty');
        $this->applicationAccessMap->add('ModerationController', '*', Role::APP_ADMIN);
        $this->hook->on('template:config:sidebar', ['template' => 'LanParty:config/sidebar']);
    }

    // Reconcile while the loss of eligibility is visible, even if the operator immediately re-enables the game.
    public static function refreshRooms($c, ?string $peer): void
    {
        $sql = "SELECT DISTINCT r.room_id FROM lanparty_rooms r JOIN lanparty_room_members m ON r.room_id=m.room_id
            JOIN users u ON u.id=r.owner_id WHERE r.closed=0 AND m.state<>'released'";
        $values = [];
        if ($peer !== null) {
            $sql .= ' AND m.peer=?';
            $values[] = $peer;
        } else {
            $sql .= ' AND u.is_active=FALSE';
        }
        $ids = $c['lanpartyPeers']->query($sql.' ORDER BY r.room_id',$values)->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $c['lanpartyRooms']->roster($id);
        }
    }

    public function getPluginName(): string        { return 'LanParty'; }
    public function getPluginDescription(): string { return t('A game launcher with leaderboards and challenges for your team.'); }
    public function getPluginAuthor(): string      { return 'Carmelo Santana'; }
    public function getPluginVersion(): string     { return '0.8.0'; }
    public function getPluginHomepage(): string    { return 'https://github.com/carmelosantana/kanboard-lan-party'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
