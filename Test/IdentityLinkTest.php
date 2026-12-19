<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/FederationHarness.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Plugin\LanParty\Model\{IdentityLink, PeerDirectory, PeerDispatcher, PeerOutbox, PeerStore, PeerTransport};
use Kanboard\Plugin\LanParty\Controller\LanPartyIdentityController;
use Kanboard\Core\Controller\AccessForbiddenException;
use KanboardTests\units\Base;

final class IdentityLinkTest extends Base
{
    use FederationHarness, EndpointHarness;

    private const A = 'https://a.example';
    private const B = 'https://b.example';
    private array $nodes = [];
    private bool $offline = false;
    private ?Closure $afterDispatch = null;

    private function pair(?string $path = null): array
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Independent SQLite hosts');
        }
        foreach ([self::A => 'amy', self::B => 'river'] as $host => $username) {
            $pdo = $this->peerDatabase($path && $host === self::B ? 'sqlite:'.$path : 'sqlite::memory:');
            $store = new PeerStore($pdo);
            $pdo->exec('PRAGMA foreign_keys=ON');
            $store->query('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, is_active INTEGER)');
            $store->query("INSERT INTO users VALUES (1,?,1),(2,'guest',1)", [$username]);
            \Kanboard\Plugin\LanParty\Schema\version_1($pdo);
            $store->query("INSERT INTO lanparty_scores (game_slug,user_id,score,created_at) VALUES ('pop',1,?,1)",
                [$host === self::A ? 900 : 1000]);
            $peer = $host === self::A ? self::B : self::A;
            $store->enroll($peer, 'gen');
            $store->query('UPDATE lanparty_peers SET approved=1');
            $transport = new PeerTransport($host, function ($peer, $body) use ($host) {
                $reply = $this->offline ? ['error'=>'unavailable'] : $this->nodes[$peer]['dispatcher']->receive($host, $body, time());
                return $this->afterDispatch ? ($this->afterDispatch)($reply) : $reply;
            });
            $directory = new PeerDirectory($store, $host, $transport, fn () => []);
            $dispatcher = new PeerDispatcher($store, $host);
            $identity = new IdentityLink($store, $directory, fn () => $this->now);
            $identity->register($dispatcher);
            $this->nodes[$host] = compact('store', 'identity', 'directory', 'transport', 'dispatcher');
        }
        return [$this->nodes[self::A]['identity'], $this->nodes[self::B]['identity']];
    }

    private function signIn(string $session, int $id = 1): array
    {
        return ['id'=>$id, 'session'=>$session, 'at'=>$this->now];
    }

    public function testBothAccountsMustConfirmFromTheOriginalSignIns(): void
    {
        [$a, $b] = $this->pair();
        $amy = $this->signIn('a');
        $river = $this->signIn('b');
        $this->assertNull($a->active(self::B, 2)); // Same username on both hosts.
        $offer = $a->begin(self::B, $amy);
        $this->assertNotNull($offer);
        $link = $offer['link_id'];
        $this->assertSame('amy', $b->claim(self::A, $river, $offer['code'])['remote_name']);
        $this->assertSame('river', $a->pending(self::B, $amy)['remote_name']);
        $this->assertFalse($b->confirm(self::A, $river, $link));
        $this->assertFalse($a->confirm(self::B, $this->signIn('other'), $link));
        $this->assertTrue($a->confirm(self::B, $amy, $link));
        $this->assertNull($a->active(self::B, 1));
        $this->assertFalse($b->confirm(self::A, $this->signIn('other'), $link));
        $this->assertTrue($b->confirm(self::A, $river, $link));
        $this->assertSame(self::A, $b->active(self::A, 1)['home']);
        $this->assertSame($a->active(self::B, 1)['player_id'], $b->active(self::A, 1)['player_id']);
        $this->assertFalse($b->confirm(self::A, $river, $link));
        $this->assertNull($b->claim(self::A, $this->signIn('guest', 2), $offer['code']));
    }

    private function link(IdentityLink $a, IdentityLink $b, array $amy, array $river): string
    {
        $offer = $a->begin(self::B, $amy);
        $this->assertNotNull($offer);
        $this->assertNotNull($b->claim(self::A, $river, $offer['code']));
        $this->assertTrue($a->confirm(self::B, $amy, $offer['link_id']));
        $this->assertTrue($b->confirm(self::A, $river, $offer['link_id']));
        return $offer['link_id'];
    }

    private function drain(string $host): void
    {
        $node = $this->nodes[$host];
        (new PeerOutbox($node['store']))->drain([$node['transport'],'exchange'], $this->now);
    }

    public function testOfflineUnlinkAndDelayedRevokeOnlyAffectTheOriginalLink(): void
    {
        [$a,$b] = $this->pair();
        $amy = $this->signIn('a');
        $river = $this->signIn('b');
        $old = $this->link($a, $b, $amy, $river);
        $player = $a->active(self::B, 1)['player_id'];
        $this->assertNull($a->begin(self::B, $amy));
        $this->offline = true;
        $this->assertFalse($b->unlink(self::A, 2, $old));
        $this->assertTrue($b->unlink(self::A, 1, $old));
        $this->drain(self::B);
        $this->assertNull($b->active(self::A, 1));
        $this->assertSame($old, $a->active(self::B, 1)['link_id']);
        $this->offline = false;
        $this->now += 5;
        $offer = $a->begin(self::B, $this->signIn('fresh-a'));
        $this->assertNotNull($offer);
        $this->assertNull($b->claim(self::A, $river, $offer['code']));
        $new = $this->link($a, $b, $this->signIn('fresh-a'), $this->signIn('fresh-b'));
        $this->now += 60;
        $this->drain(self::B);
        $this->assertNotSame($old, $new);
        $this->assertSame($new, $a->active(self::B, 1)['link_id']);
        $this->assertSame($player, $b->active(self::A, 1)['player_id']);
        $this->assertFalse($a->unlink(self::B, 1, $old));
        $this->assertTrue($a->unlink(self::B, 1, $new));
        $this->drain(self::A);
        $this->assertNull($b->active(self::A, 1));
        foreach ([self::A=>900, self::B=>1000] as $host=>$score) {
            $this->assertSame([1,$score], $this->nodes[$host]['store']->query(
                'SELECT user_id,score FROM lanparty_scores')->fetch(PDO::FETCH_NUM));
            $this->assertSame(2, (int) $this->nodes[$host]['store']->query(
                "SELECT COUNT(*) FROM lanparty_links WHERE user_id=1 AND state='revoked'")->fetchColumn());
        }
    }

    public function testUnlinkInvalidatesPendingConfirmationsAndExpiredCodesCannotBeClaimed(): void
    {
        [$a,$b] = $this->pair();
        $old = $this->link($a, $b, $this->signIn('a'), $this->signIn('b'));
        $this->now++;
        $amy = $this->signIn('fresh-a');
        $river = $this->signIn('fresh-b');
        $offer = $a->begin(self::B, $amy);
        $this->assertNotNull($b->claim(self::A, $river, $offer['code']));
        $this->assertTrue($a->confirm(self::B, $amy, $offer['link_id']));
        $this->assertTrue($a->unlink(self::B, 1, $old));
        $this->assertFalse($b->confirm(self::A, $river, $offer['link_id']));
        $this->assertNull($a->active(self::B, 1));
        $this->now++;
        $expired = $a->begin(self::B, $this->signIn('another'));
        $this->now += 300;
        $this->assertNull($b->claim(self::A, $river, $expired['code']));
    }

    public function testGrantsAreScopedToALiveLocalAccountPeerGenerationAndExactLink(): void
    {
        [$a,$b] = $this->pair();
        $id = $this->link($a, $b, $this->signIn('a'), $this->signIn('b'));
        $game = 'https://studio.example/games/Game';
        $store = $this->nodes[self::A]['store'];
        $this->assertNull($a->granted(self::B, 1, $id, 'save', $game));
        $this->assertFalse($a->setGrant(self::B, 2, $id, 'save', $game, true));
        $this->assertTrue($a->setGrant(self::B, 1, $id, 'save', $game, true));
        $this->assertNull($a->granted(self::B, 1, $id, 'scores', $game));
        $this->assertNull($a->granted(self::B, 1, $id, 'save', strtolower($game)));
        $this->assertSame($id, $a->granted(self::B, 1, $id, 'save', $game)['link_id']);
        $this->assertSame(1, (int) $a->byLink(self::B, $id)['user_id']);
        $this->assertTrue($a->setGrant(self::B, 1, $id, 'save', $game, false));
        $this->assertNull($a->granted(self::B, 1, $id, 'save', $game));
        $this->assertTrue($a->setGrant(self::B, 1, $id, 'save', $game, true));
        $store->query('UPDATE users SET is_active=0 WHERE id=1');
        $this->assertNull($a->byLink(self::B, $id));
        $this->assertNull($a->granted(self::B, 1, $id, 'save', $game));
        $this->assertSame('forbidden', $this->nodes[self::B]['directory']->request(self::A, 'link.confirm',
            ['link_id'=>$id], $id)['error']);
        $store->query('UPDATE users SET is_active=1 WHERE id=1');
        $this->assertTrue($a->unlink(self::B, 1, $id));
        $this->assertNull($a->granted(self::B, 1, $id, 'save', $game));
        $this->assertTrue($b->setGrant(self::A, 1, $id, 'save', $game, true));
        $this->nodes[self::B]['store']->query("UPDATE lanparty_peers SET generation='other'");
        $this->assertNull($b->granted(self::A, 1, $id, 'save', $game));
    }

    public function testOverlappingConfirmationsOnTwoConnectionsHaveOneWinner(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lp-link');
        try {
            [$a,$b] = $this->pair($path);
            $other = new IdentityLink(new PeerStore(new PDO('sqlite:'.$path)),
                $this->nodes[self::B]['directory'], fn () => $this->now);
            $amy = $this->signIn('a');
            $river = $this->signIn('b');
            $offer = $a->begin(self::B, $amy);
            $id = $offer['link_id'];
            $this->assertNotNull($b->claim(self::A, $river, $offer['code']));
            $this->assertTrue($a->confirm(self::B, $amy, $id));
            // Second tab commits while the first tab's successful reply is in flight.
            $this->afterDispatch = function ($reply) use ($other, $river, $id) {
                $this->afterDispatch = null;
                $this->assertTrue($reply['ok']);
                $this->assertTrue($other->confirm(self::A, $river, $id));
                return $reply;
            };
            $this->assertFalse($b->confirm(self::A, $river, $id));
            $this->assertSame($a->active(self::B, 1)['player_id'], $b->active(self::A, 1)['player_id']);
            $this->assertSame('forbidden', $this->nodes[self::B]['directory']->request(self::A, 'link.confirm',
                ['link_id'=>$id])['error']);
        } finally {
            unlink($path);
        }
    }

    public function testCancelWhileConfirmationIsInFlightRevokesTheRemoteCommit(): void
    {
        [$a,$b] = $this->pair();
        $amy = $this->signIn('a');
        $river = $this->signIn('b');
        $offer = $a->begin(self::B, $amy);
        $id = $offer['link_id'];
        $this->assertNotNull($b->claim(self::A, $river, $offer['code']));
        $this->assertTrue($a->confirm(self::B, $amy, $id));
        $this->afterDispatch = function ($reply) use ($b, $river, $id) {
            $this->afterDispatch = null;
            $this->assertTrue($reply['ok']);
            $this->assertTrue($b->cancel(self::A, $river, $id));
            return $reply;
        };
        $this->assertFalse($b->confirm(self::A, $river, $id));
        $this->drain(self::B);
        $this->assertNull($a->active(self::B, 1));
        $this->assertNull($b->active(self::A, 1));
    }

    public function testPlayerFormUsesSignedInAccountAndRequiresCsrf(): void
    {
        $this->setUpEndpoints();
        $store = new PeerStore($this->container['db']->getConnection());
        $store->enroll(self::B, 'gen');
        $store->query('UPDATE lanparty_peers SET approved=1');
        $directory = new PeerDirectory($store, self::A, new PeerTransport(self::A), fn () => []);
        $this->container['lanpartyDirectory'] = $directory;
        $this->container['lanpartyIdentity'] = new IdentityLink($store, $directory);
        IdentityLink::onSignIn($this->container);
        $this->post(['command'=>'begin','peer'=>self::B,'user_id'=>1]);
        $response = $this->createMock(\Kanboard\Core\Http\Response::class);
        $response->expects($this->once())->method('html')->with($this->callback(function ($html) {
            return str_contains($html, 'name="csrf_token"') && preg_match('/<code>[a-f0-9]{32}<\/code>/', $html);
        }));
        $this->container['response'] = $response;
        (new LanPartyIdentityController($this->container))->update();
        $this->assertSame(2, (int) $store->query('SELECT user_id FROM lanparty_links')->fetchColumn());
        $this->post(['command'=>'begin','peer'=>self::B,'csrf_token'=>null]);
        $this->expectException(AccessForbiddenException::class);
        (new LanPartyIdentityController($this->container))->update();
    }

    public function testDeletedAccountCannotPassItsLinkToAReusedUserId(): void
    {
        [$a, $b] = $this->pair();
        $id = $this->link($a, $b, $this->signIn('a'), $this->signIn('b'));
        $store = $this->nodes[self::A]['store'];
        $store->query('DELETE FROM users WHERE id=1');
        $store->query("INSERT INTO users VALUES (1,'amy',1)");
        $this->assertNull($a->byLink(self::B, $id));
        $this->assertFalse($store->query('SELECT player_id FROM lanparty_home_players WHERE user_id=1')->fetchColumn());
    }

    public function testEarlyVisitorConfirmationKeepsBothNamesAndShowsHomeFirst(): void
    {
        $this->setUpEndpoints();
        [$a,$b] = $this->pair();
        $this->container['lanpartyDirectory'] = $this->nodes[self::B]['directory'];
        $this->container['lanpartyIdentity'] = $b;
        IdentityLink::onSignIn($this->container);
        $offer = $a->begin(self::B, $this->signIn('a'));
        $this->assertNotNull($b->claim(self::A, session_get('lanparty_identity_auth'), $offer['code']));
        $this->post(['command'=>'confirm','peer'=>self::A,'link_id'=>$offer['link_id']]);
        $response = $this->createMock(\Kanboard\Core\Http\Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(function ($html) {
            $html = strip_tags($html);
            $this->assertStringContainsString('guest on https://b.example with amy on https://a.example', $html);
            $this->assertStringNotContainsString('This link confirmation has expired', $html);
            $this->assertStringContainsString('https://a.example → https://b.example', $html);
        });
        $this->container['response'] = $response;
        (new LanPartyIdentityController($this->container))->update();
    }
}
