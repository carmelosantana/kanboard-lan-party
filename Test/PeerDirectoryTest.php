<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/FederationHarness.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Plugin\LanParty\Model\{PeerDirectory, PeerDispatcher, PeerOutbox, PeerStore, PeerTransport};
use Kanboard\Plugin\LanParty\Controller\LanPartyPeersController;
use Kanboard\Core\Controller\AccessForbiddenException;
use KanboardTests\units\Base;

final class PeerDirectoryTest extends Base
{
    use FederationHarness, EndpointHarness;
    public function testMappingAndPeerRemovalNotifyRoomAuthorityBeforeCommit(): void
    {
        $this->setUpEndpoints();
        $store = new PeerStore($this->container['db']->getConnection());
        $peer = 'https://b.example';
        $store->enroll($peer,'gen');
        $store->query('UPDATE lanparty_peers SET approved=1');
        $events = [];
        $directory = new PeerDirectory($store,'https://a.example',new PeerTransport('https://a.example'),
            fn () => ['race'=>[]],function ($origin,$slug) use (&$events) { $events[] = [$origin,$slug]; });
        $directory->map($peer,'race','https://studio.example/game',['race/1']);
        $directory->map($peer,'race','',[]);
        $directory->revoke($peer,time());
        $this->assertSame([[$peer,'race'],[$peer,null]],$events);
    }

    public function testApprovalRequiresVerificationAndShowsOutboxStatus(): void
    {
        (new \Kanboard\Plugin\LanParty\Plugin($this->container))->initialize();
        $this->setUpEndpoints();
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $this->container['lanpartyDirectory'] = new PeerDirectory($this->container['lanpartyPeers'],
            'https://a.example', new PeerTransport('https://a.example'), fn () => []);
        $fields = ['command'=>'approve','origin'=>'https://b.example'];
        $this->post($fields+['csrf_token'=>$this->container['token']->getCSRFToken()]);
        try {
            (new LanPartyPeersController($this->container))->update();
            $this->fail('Missing verification must not enroll a peer');
        } catch (AccessForbiddenException) {
            $this->assertNull($this->container['lanpartyPeers']->peer($fields['origin']));
        }
        $this->post($fields+['verified'=>'1','csrf_token'=>$this->container['token']->getCSRFToken()]);
        $response = $this->createMock(\Kanboard\Core\Http\Response::class);
        $response->expects($this->once())->method('html')->with($this->callback(function ($html) {
            return str_contains($html,'expires_at') && str_contains($html,'Pending mutual approval')
                && str_contains($html,'data-lp-failed="0"');
        }));
        $this->container['response'] = $response;
        (new LanPartyPeersController($this->container))->update();
        $this->assertSame(0, (int) $this->container['lanpartyPeers']->peer($fields['origin'])['approved']);
    }

    public function testSenderEnforcesDeadlineAndEarlierGenerationsCannotReturn(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Independent in-memory SQLite hosts');
        }
        $home = 'https://a.example';
        $peer = 'https://b.example';
        $db = new PeerStore($this->peerDatabase());
        $directory = new PeerDirectory($db, $home, new PeerTransport($home), fn () => []);
        $dispatcher = new PeerDispatcher($db, $home);
        $directory->register($dispatcher);
        $old = $directory->approve($peer, null, time()-901);
        $sender = new PeerTransport($peer, fn ($to, $body) => $dispatcher->receive($peer, $body, time()));
        $reply = $sender->exchange(['peer'=>$home,'generation'=>$old['generation'],'operation'=>'peer.approve',
            'operation_id'=>'late','payload'=>'{}']);
        $this->assertSame(['error'=>'forbidden'], $reply);
        $directory->revoke($peer, time());
        $directory->approve($peer, null, time());
        $directory->revoke($peer, time());
        $this->expectException(InvalidArgumentException::class);
        $directory->approve($peer, ['origin'=>$peer,'recipient'=>$home,'generation'=>$old['generation'],'expires_at'=>time()+600], time());
    }

    public function testReadsReturnLiveDataWithoutPersistingBodies(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Independent in-memory SQLite hosts');
        }
        $home = 'https://a.example';
        $peer = 'https://b.example';
        $db = new PeerStore($this->peerDatabase());
        $dispatcher = new PeerDispatcher($db, $home);
        $directory = new PeerDirectory($db, $home, new PeerTransport($home), fn () => ['arcade'=>[]]);
        $directory->register($dispatcher);
        $generation = $directory->approve($peer, null, time())['generation'];
        $sender = new PeerTransport($peer, fn ($to, $body) => $dispatcher->receive($peer, $body, time()));
        $row = ['peer'=>$home,'generation'=>$generation, 'payload'=>'{}'];
        $sender->exchange($row+['operation'=>'peer.approve','operation_id'=>'confirm']);
        $read = $row+['operation'=>'games.list','operation_id'=>'view'];
        $this->assertSame([], $sender->exchange($read)['games']);
        $directory->map($peer, 'arcade', 'https://publisher.example/game', ['race/1']);
        $this->assertCount(1, $sender->exchange($read)['games']);
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM lanparty_receipts WHERE operation_id='view'")->fetchColumn());
    }


    public function testPairingExchangeAndRevocation(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Independent in-memory SQLite hosts');
        }
        $a = 'https://a.example';
        $b = 'https://b.example';
        $game = 'https://publisher.example/game';
        $enabled = [$a=>['pop'=>[]],$b=>['bubble'=>[], 'private'=>[]]];
        $nodes = [];
        foreach ([$a,$b] as $host) {
            $db = new PeerStore($this->peerDatabase());
            $transport = new PeerTransport($host, function ($peer, $body) use (&$nodes, $host) {
                return $nodes[$peer]['dispatcher']->receive($host, $body, time());
            });
            $dispatcher = new PeerDispatcher($db, $host);
            $outbox = new PeerOutbox($db);
            $directory = new PeerDirectory($db, $host, $transport, function () use (&$enabled, $host) {
                return $enabled[$host];
            });
            $directory->register($dispatcher);
            $nodes[$host] = compact('directory', 'transport', 'dispatcher', 'outbox');
        }
        $first = $nodes[$a]['directory'];
        $second = $nodes[$b]['directory'];
        $invite = $first->approve($b, null, $this->now);
        $this->assertSame([], $first->discover($b));
        $second->approve($a, $invite, $this->now);
        foreach ($nodes as $node) {
            $node['outbox']->drain([$node['transport'],'exchange'], $this->now);
        }
        $first->map($b,'pop',$game,['race/1']);
        $second->map($a,'bubble',$game,['race/1','race/2']);
        $this->assertSame([['game_id'=>$game, 'protocols'=>['race/1','race/2']]], $first->discover($b));
        $this->assertSame('pop', $first->resolve($b,$game,'race/1'));
        $this->assertNull($first->resolve($b,$game,'race/2'));
        $this->assertNull($first->resolve($b,$game.'x','race/1'));
        unset($enabled[$b]['bubble']);
        $this->assertSame([], $first->discover($b));
        $first->revoke($b, $this->now);
        $this->assertNull($first->resolve($b,$game,'race/1'));
        $nodes[$a]['outbox']->drain([$nodes[$a]['transport'],'exchange'], $this->now);
        $this->assertSame([], $second->active());
        $this->assertNotSame($invite['generation'], $first->approve($b, null, $this->now)['generation']);
        $this->expectException(InvalidArgumentException::class);
        $second->approve($a, $invite, $this->now + 3600);
    }

    public function testOnlyAdminsCanApprove(): void
    {
        $this->setUpEndpoints();
        $this->post(['origin'=>'https://b.example']);
        $this->expectException(AccessForbiddenException::class);
        (new LanPartyPeersController($this->container))->update();
    }

    public function testPeerSettingsHaveAnAdminRouteAndCsrfForms(): void
    {
        (new \Kanboard\Plugin\LanParty\Plugin($this->container))->initialize();
        $this->setUpEndpoints();
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $this->get([]);
        $response = $this->createMock(\Kanboard\Core\Http\Response::class);
        $response->expects($this->once())->method('html')->with($this->callback(function ($html) {
            return str_contains($html,'name="csrf_token"') && str_contains($html,'name="verified"');
        }));
        $this->container['response'] = $response;
        (new LanPartyPeersController($this->container))->index();
        $this->post(['origin'=>'https://b.example','csrf_token'=>null]);
        $this->expectException(AccessForbiddenException::class);
        (new LanPartyPeersController($this->container))->update();
    }
}
