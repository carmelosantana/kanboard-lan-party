<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/FederationHarness.php';
require_once __DIR__.'/EndpointHarness.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanParty\Model\{PeerStore,PeerDirectory,PeerTransport,PeerDispatcher,RoomService,GameAdapter};
use Kanboard\Plugin\LanParty\Schema;

final class RoomServiceTest extends Base
{
    use FederationHarness, EndpointHarness;
    private const HOST = 'https://host.example';
    private const PEER = 'https://peer.example';
    private const ID = 'https://publisher.example/race';
    private bool $allowed = true;
    private bool $confirm = true;
    private int $released = 0;
    private int $finishes = 0;
    private bool $enabled = true;

    public function testAvailabilityAndRejectedReadPermanentlyReleaseInvalidSeats(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send] = $this->prepare($this->peerDatabase());
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->allowed = false;
        $this->assertFalse($rooms->joinable(self::PEER,1,$p['player'],$room,self::ID,'race/1'));
        $this->assertSame(1,$this->released);
        $this->allowed = true;
        $this->assertTrue($send('room.join',$this->payload($room,'friend'))['ok']);
        $this->allowed = false;
        $this->assertSame('forbidden',$send('room.read',$p)['error']);
        $this->assertSame(2,$this->released);
        $this->allowed = true;
        $this->assertSame(1,$send('room.read',$p)['occupied']);
    }

    public function testMappingRemovalAndGameDisableInvalidateBeforeRestoration(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send,$store] = $this->prepare($this->peerDatabase());
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $this->assertIsCallable([$rooms,'invalidateMapping']);
        $store->transaction(fn () => $rooms->invalidateMapping('https://other.example','race'));
        $this->assertSame(0,$this->released);
        $store->transaction(fn () => $rooms->invalidateMapping(self::PEER,'race'));
        $this->assertSame(1,$this->released);
        $this->assertSame(['owner:1'],$rooms->roster($room)['members']);
        $this->assertTrue($send('room.join',$this->payload($room,'friend'))['ok']);
        $rooms->disableGame('race');
        $this->assertNull($rooms->roster($room));
        $this->assertSame(2,$this->released);
    }

    public function testOwnerExitClosesRoom(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send] = $this->prepare($this->peerDatabase());
        $this->assertTrue($send('room.join',$this->payload($room,'friend'))['ok']);
        $this->assertFalse($rooms->exit($room,'owner:2'));
        $this->assertTrue($rooms->exit($room,'owner:1'));
        $this->assertNull($rooms->roster($room));
        $this->assertSame(1,$this->released);
    }

    public function testLeaveFindsLiveSeatAfterLostRetryAndRejectsWrongPlayer(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send] = $this->prepare($this->peerDatabase());
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $this->now += 31;
        $failed = $this->payload($room,'friend');
        $this->assertSame('conflict',$send('room.join',$failed)['error']);
        $this->assertArrayHasKey('error',$send('room.leave',['player'=>hash('sha256','other')]+$p));
        $this->assertArrayHasKey('error',$send('room.leave',$failed));
        $this->assertCount(2,$rooms->roster($room)['members']);
        unset($failed['attempt']);
        $this->assertTrue($send('room.leave',$failed)['ok']);
        $this->assertArrayHasKey('error',$send('room.leave',$failed));
        $this->assertCount(1,$rooms->roster($room)['members']);
    }

    public function testFinishRequiresLiveConfirmedMembership(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send,$store,$dir] = $this->prepare($this->peerDatabase());
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertFalse($rooms->finish($room,'race',[]));
        $this->now += 30;
        $this->assertFalse($rooms->finish($room,'race',[]));
        $this->assertSame(1,$this->released);
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $this->enabled = false;
        $this->assertFalse($rooms->finish($room,'race',[]));
        $this->enabled = true;
        $this->assertCount(1,$rooms->roster($room)['members']);
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $dir->revoke(self::PEER,$this->now);
        $this->assertFalse($rooms->finish($room,'race',[]));
        $this->assertSame(2,$this->released);
        $this->assertSame(0,$this->finishes);
    }

    public function testRejectedGameCallbacksRollBackTheirWrites(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send,$store,$dir] = $this->prepare($this->peerDatabase());
        $store->query('CREATE TABLE partial_result (points INTEGER)');
        $reject = function () use ($store) {
            $store->query('INSERT INTO partial_result VALUES (1)');
            return false;
        };
        $adapter = new GameAdapter('race/1','/play',$reject,fn () => true,$reject);
        $failing = new RoomService($store,$dir,fn () => $this->friendship,fn () => $adapter,fn () => $this->now);
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertFalse($failing->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $this->assertSame(0,(int) $store->query('SELECT COUNT(*) FROM partial_result')->fetchColumn());
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $this->assertFalse($failing->finish($room,'race',[]));
        $this->assertSame(0,(int) $store->query('SELECT COUNT(*) FROM partial_result')->fetchColumn());
        $this->assertTrue($rooms->finish($room,'race',[]));
    }

    public function testAutoStartReopensOnReleaseUntilTheOwnerCloses(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        $adapter = new GameAdapter('race/1','/play',fn () => true,fn () => true,fn () => true,'duel',2,true);
        [$rooms,,$send] = $this->prepare($this->peerDatabase(),$adapter);
        $this->assertNull($rooms->create(1,'race',self::ID,'race/1','race',2));
        $this->assertNull($rooms->create(1,'race',self::ID,'race/1','duel',3));
        $room = $rooms->create(1,'race',self::ID,'race/1');
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $read = $send('room.read',$p);
        $this->assertSame('duel',$read['mode']);
        $this->assertSame('friends',$read['visibility']);
        $this->assertFalse($read['started']);
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $this->assertTrue($send('room.read',$p)['started']);
        $this->assertTrue($rooms->exit($room,$p['attempt']));
        $other = $this->payload($room,'other');
        $this->assertTrue($rooms->joinable(self::PEER,1,$other['player'],$room,self::ID,'race/1',true));
        $this->assertFalse($send('room.read',$other)['started']);
        $this->assertFalse($rooms->finish($room,'race',[]));
        $this->assertTrue($send('room.join',$other)['ok']);
        $this->assertTrue($rooms->redeem($room,'race',$other['attempt'],str_repeat('a',64)));
        $this->assertTrue($rooms->finish($room,'race',[]));
        $this->assertFalse($rooms->joinable(self::PEER,1,$other['player'],$room,self::ID,'race/1',true));
    }

    public function testReleasedFriendshipDoesNotReinstateASeat(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send,$store] = $this->prepare($this->peerDatabase());
        $p = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$p)['ok']);
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $before = $rooms->roster($room);
        $this->friendship = 'new-friendship';
        $after = $store->transaction(fn () => $rooms->roster($room));
        $this->assertSame(['game'=>'race','revision'=>$before['revision']+1,'members'=>['owner:1']],$after);
        $this->assertSame(1,$this->released);
        $this->friendship = 'friends';
        $this->assertSame($after,$rooms->roster($room));
        $this->assertTrue($send('room.join',$this->payload($room,'friend'))['ok']);
    }

    public function testInterruptedHandoffCanRetryButOnlyFinishOnce(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send,$store,$dir] = $this->prepare($this->peerDatabase());
        $p = $this->payload($room,'friend');
        $held = $send('room.join',$p);
        $this->assertTrue($held['ok']);
        $store->query("CREATE TRIGGER fail_confirm BEFORE UPDATE OF state ON lanparty_room_members
            WHEN NEW.state='active' BEGIN SELECT RAISE(ABORT,'interrupted'); END");
        try {
            $rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64));
            $this->fail('confirmation should be rolled back');
        } catch (PDOException) {
            $this->assertCount(1,$rooms->roster($room)['members']);
        }
        $store->query('DROP TRIGGER fail_confirm');
        $this->assertSame($held,$send('room.join',$p));
        $this->assertTrue($rooms->redeem($room,'race',$p['attempt'],str_repeat('a',64)));
        $this->assertFalse($rooms->finish($room,'race',['attempt'=>bin2hex(random_bytes(16))]));
        $this->assertSame(0,$this->finishes);
        $this->assertTrue($rooms->finish($room,'race',['attempt'=>$p['attempt']]));
        $this->assertFalse($rooms->finish($room,'race',[]));
        $none = new RoomService($store,$dir,fn () => true,fn () => null);
        $this->assertNull($none->create(1,'race',self::ID,'race/1','race',2));
    }
    private string $friendship = "friends";
    public function testJoinPageRetriesOnlyLostResponsesAndCanLeaveWithoutSession(): void
    {
        (new \Kanboard\Plugin\LanParty\Plugin($this->container))->initialize();
        $this->setUpEndpoints();
        $store = $this->container['lanpartyPeers'];
        $store->enroll(self::HOST,'gen');
        $store->query('UPDATE lanparty_peers SET approved=1');
        $requests = [];
        $transport = new PeerTransport(self::PEER,function ($to,$body) use (&$requests) {
            $requests[] = json_decode($body,true);
            return match (count($requests)) {
                1 => ['error'=>'unavailable'],
                2 => ['error'=>'conflict'],
                3 => ['ok'=>true,'ttl'=>12],
                default => ['ok'=>true],
            };
        });
        $dir = new PeerDirectory($store,self::PEER,$transport,fn () => ['arcade'=>[]]);
        $dir->map(self::HOST,'arcade',self::ID,['race/1']);
        $this->container['lanpartyDirectory'] = $dir;
        $this->container['lanpartyAdapters'] = ['arcade'=>new GameAdapter('race/1','/play',
            fn () => true,fn () => true,fn () => true)];
        $params = ['peer'=>self::HOST,'room'=>bin2hex(random_bytes(16)),'slug'=>'arcade'];
        $visit = function ($command) use ($params) {
            $command ? $this->post($params+['command'=>$command,'csrf_token'=>$this->container['token']->getCSRFToken()]) : $this->get($params);
            $response = $this->createMock(\Kanboard\Core\Http\Response::class);
            $response->method('html')->willReturnCallback(function ($value) use (&$html) { $html = $value; });
            $this->container['response'] = $response;
            $controller = new \Kanboard\Plugin\LanParty\Controller\LanPartyRoomController($this->container);
            $command ? $controller->update() : $controller->index();
            return $html;
        };
        $lost = $visit('join');
        $denied = $visit('join');
        $this->assertStringContainsString('data-lp-handoff',$visit('join'));
        $this->assertSame($requests[0]['payload'],$requests[1]['payload']);
        $this->assertNotSame($requests[0]['operation_id'],$requests[1]['operation_id']);
        $this->assertNotSame($requests[1]['payload']['attempt'],$requests[2]['payload']['attempt']);
        foreach ([$lost,$denied] as $html) {
            $this->assertStringContainsString('currently unavailable',$html);
            $this->assertStringContainsString('Leave room',$html);
        }
        $this->assertStringContainsString('Leave room',$visit(null));
        $visit('leave');
        $this->assertSame('room.leave',$requests[3]['operation']);
        $this->assertArrayNotHasKey('attempt',$requests[3]['payload']);
        $this->assertStringContainsString('Friends',$visit('create'));
        \Kanboard\Plugin\LanParty\Plugin::refreshRooms($this->container,null);
        $dir->map(self::HOST,'arcade','',[]);
        $this->assertStringContainsString('currently unavailable',$visit('join'));
        $this->assertCount(4,$requests);
    }

    public function testRoomPageAndCsrfGuard(): void
    {
        (new \Kanboard\Plugin\LanParty\Plugin($this->container))->initialize();
        $this->setUpEndpoints();
        $this->get(['slug'=>'arcade']);
        $response = $this->createMock(\Kanboard\Core\Http\Response::class);
        $response->expects($this->once())->method('html')->with($this->callback(fn ($html) =>
            str_contains($html,'Multiplayer room') && !str_contains($html,'name="proof"')));
        $this->container['response'] = $response;
        (new \Kanboard\Plugin\LanParty\Controller\LanPartyRoomController($this->container))->index();
        $this->post(['slug'=>'arcade','command'=>'create','csrf_token'=>null]);
        $this->expectException(\Kanboard\Core\Controller\AccessForbiddenException::class);
        (new \Kanboard\Plugin\LanParty\Controller\LanPartyRoomController($this->container))->update();
    }
    public function testDifferentHostsRaceForLastSeat(): void
    {
        if (!function_exists('proc_open') || !in_array(DB_DRIVER,['sqlite','mysql','postgres'],true)) {
            $this->markTestSkipped('Requires separate PHP worker processes');
        }
        $path = null;
        $workers = [];
        try {
            if (DB_DRIVER === 'sqlite') {
                $path = tempnam(sys_get_temp_dir(),'lp-capacity-');
                $connection = ['sqlite:'.$path];
                $pdo = $this->peerDatabase($connection[0]);
            } else {
                require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
                $pdo = $this->container['db']->getConnection();
                Schema\version_4($pdo);
                $driver = DB_DRIVER === 'mysql' ? 'mysql' : 'pgsql';
                $dsn = $driver.':host='.DB_HOSTNAME.';dbname='.DB_NAME.(DB_PORT ? ';port='.DB_PORT : '');
                $connection = [$dsn,DB_USERNAME,DB_PASSWORD];
            }
            [, $room, , $store,$dir] = $this->prepare($pdo);
            $store->enroll('https://third.example','gen');
            $store->query('UPDATE lanparty_peers SET approved=1');
            $dir->map('https://third.example','race',self::ID,['race/1']);
            $code = <<<'WORKER'
            use Kanboard\Plugin\LanParty\Model\{PeerStore,PeerDirectory,PeerTransport,PeerDispatcher,RoomService,GameAdapter};
            foreach (['PeerStore','PeerDirectory','PeerTransport','PeerDispatcher','RoomAvailability','RoomService','GameAdapter'] as $name) {
                require 'Model/'.$name.'.php';
            }
            $store = new PeerStore(new PDO(...json_decode(fgets(STDIN),true,8,JSON_THROW_ON_ERROR)));
            $host = 'https://host.example';
            $dir = new PeerDirectory($store,$host,new PeerTransport($host),fn () => ['race'=>[]]);
            $dispatcher = new PeerDispatcher($store,$host);
            $game = new GameAdapter('race/1','/play',fn () => true,fn () => true,fn () => true);
            $rooms = new RoomService($store,$dir,fn () => true,fn () => $game);
            $rooms->register($dispatcher);
            $transport = new PeerTransport($argv[1],fn ($to,$body) => $dispatcher->receive($argv[1],$body,time()));
            echo "ready\n";
            $result = $transport->exchange(['peer'=>$host,'generation'=>'gen','operation'=>'room.join',
                'operation_id'=>'join','payload'=>fgets(STDIN)]);
            echo $result['error'] ?? 'admitted';
            WORKER;
            foreach ([self::PEER,'https://third.example'] as $peer) {
                $process = proc_open([PHP_BINARY,'-r',$code,$peer],[['pipe','r'],['pipe','w']],$pipes,dirname(__DIR__));
                $workers[$peer] = [$process,$pipes];
                fwrite($pipes[0],json_encode($connection,JSON_THROW_ON_ERROR)."\n");
                $this->assertSame("ready\n",fgets($pipes[1]));
            }
            foreach ($workers as $peer=>[, $pipes]) {
                fwrite($pipes[0],json_encode($this->payload($room,$peer))."\n");
            }
            $results = array_map(fn ($worker) => stream_get_contents($worker[1][1]),$workers);
            sort($results);
            $this->assertSame(['admitted','conflict'],$results);
            $this->assertSame(1,(int) $store->query('SELECT COUNT(*) FROM lanparty_room_members')->fetchColumn());
        } finally {
            foreach ($workers as [$process,$pipes]) {
                fclose($pipes[0]);
                fclose($pipes[1]);
                proc_close($process);
            }
            if ($path !== null) {
                unlink($path);
            }
        }
    }

    public function testVisitorUsesOnlyLocalAdapterAndPostsOneTimeProof(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite hosts');
        [$rooms,$room,$send,$store] = $this->prepare($this->peerDatabase());
        $dispatcher = new PeerDispatcher($store,self::HOST);
        $rooms->register($dispatcher);
        $b = new PeerStore($this->peerDatabase());
        $b->enroll(self::HOST,'gen');
        $b->query('UPDATE lanparty_peers SET approved=1');
        $visitorTime = $this->now + 45;
        $transport = new PeerTransport(self::PEER,function ($to,$body) use ($dispatcher,&$visitorTime) {
            $visitorTime += 3;
            return $dispatcher->receive(self::PEER,$body,time());
        });
        $dir = new PeerDirectory($b,self::PEER,$transport,fn () => ['other'=>[]]);
        $dir->map(self::HOST,'other',self::ID,['race/1']);
        $adapter = new GameAdapter('race/1','/game/enter',fn () => true,fn () => true,fn () => true);
        $visitor = new RoomService($b,$dir,fn () => true,fn () => $adapter,function () use (&$visitorTime) { return $visitorTime; });
        $handoff = $visitor->reserve(self::HOST,hash('sha256','friend'),$room,'other');
        $this->assertSame($visitorTime+27,$handoff['expires_at'] ?? null);
        $this->now += 8;
        $retry = $visitor->reserve(self::HOST,hash('sha256','friend'),$room,'other',$handoff);
        $this->assertSame($visitorTime+19,$retry['expires_at']);
        $this->assertSame($handoff['attempt'],$retry['attempt']);
        $this->assertSame(self::HOST.'/game/enter',$handoff['action']);
        $this->assertTrue($rooms->redeem($room,'race',$handoff['attempt'],$handoff['proof']));
        $this->assertFalse($rooms->redeem($room,'race',$handoff['attempt'],$handoff['proof']));
        $this->assertStringNotContainsString($handoff['proof'],implode('', $store->query('SELECT result_json FROM lanparty_receipts')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertTrue($visitor->leave(self::HOST,hash('sha256','friend'),$room,'other',$handoff['attempt']));
        $this->assertCount(1,$rooms->roster($room)['members']);
    }


    private function prepare(PDO $pdo, ?GameAdapter $adapter = null): array
    {
        require_once __DIR__.'/../Schema/Rooms.php';
        Schema\createRoomTables($pdo);
        $store = new PeerStore($pdo);
        $store->enroll(self::PEER,'gen');
        $store->query('UPDATE lanparty_peers SET approved=1');
        $dir = new PeerDirectory($store,self::HOST,new PeerTransport(self::HOST),fn () => ['race'=>[]]);
        $dir->map(self::PEER,'race',self::ID,['race/1']);
        $dispatcher = new PeerDispatcher($store,self::HOST);
        $adapter ??= new GameAdapter('race/1','/play',fn () => $this->confirm,
            function () { ++$this->released; },function () use ($pdo) {
                $this->assertTrue($pdo->inTransaction());
                ++$this->finishes;
                return true;
            });
        $rooms = new RoomService($store,$dir,fn () => $this->allowed ? $this->friendship : null,fn () => $this->enabled ? $adapter : null,fn () => $this->now);
        $rooms->register($dispatcher);
        $transport = new PeerTransport(self::PEER,fn ($to,$body) => $dispatcher->receive(self::PEER,$body,time()));
        $send = fn ($op,$payload) => $transport->exchange(['peer'=>self::HOST,'generation'=>'gen','operation'=>$op,
            'operation_id'=>bin2hex(random_bytes(16)),'payload'=>json_encode($payload)]);
        $room = $rooms->create(1,'race',self::ID,'race/1','race',2);
        return [$rooms,$room,$send,$store,$dir];
    }

    private function payload(string $room, string $name): array
    {
        return ['room'=>$room,'game_id'=>self::ID,'protocol'=>'race/1','player'=>hash('sha256',$name),
            'attempt'=>bin2hex(random_bytes(16)), 'proof_hash'=>hash('sha256',str_repeat('a',64))];
    }

    public function testCapacityExpiryReplayAndHandoff(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        Schema\version_4($pdo);
        [$rooms,$room,$send,$store,$dir] = $this->prepare($pdo);
        $first = $this->payload($room,'friend');
        $second = $this->payload($room,'other');
        $this->allowed = false;
        $this->assertSame('forbidden',$send('room.join',$first)['error']);
        $this->allowed = true;
        $this->assertSame('forbidden',$send('room.join',['protocol'=>'race/2']+$first)['error']);
        $held = $send('room.join',$first);
        $this->assertSame(30,$held['ttl'] ?? null);
        $this->now += 7;
        $this->assertSame(23,$send('room.join',$first)['ttl']);
        $this->assertSame('conflict',$send('room.join',$second)['error']);
        $this->now += 23;
        $this->assertFalse($rooms->redeem($room,'race',$first['attempt'],str_repeat('a',64)));
        $this->assertTrue($send('room.join',$second)['ok']);
        $this->assertFalse($rooms->redeem($room,'wrong',$second['attempt'],str_repeat('a',64)));
        $this->assertFalse($rooms->redeem($room,'race',$second['attempt'],str_repeat('b',64)));
        $this->now += 29;
        $this->assertTrue($rooms->redeem($room,'race',$second['attempt'],str_repeat('a',64)));
        $this->assertFalse($rooms->redeem($room,'race',$second['attempt'],str_repeat('a',64)));
        $this->assertCount(2,$rooms->roster($room)['members']);
        $this->assertTrue($send('room.leave',$second)['ok']);
        $this->assertCount(1,$rooms->roster($room)['members']);
        $this->assertTrue($send('room.join',$this->payload($room,'third'))['ok']);
        $rooms->close(1,$room);
        $this->assertNull($rooms->roster($room));
        $this->assertGreaterThanOrEqual(2,$this->released);
        $this->assertArrayHasKey('error',$send('room.join',$this->payload($room,'fourth')));
    }

    public function testFailedHandoffReleasesAndRevocationStopsUse(): void
    {
        if (DB_DRIVER !== 'sqlite') $this->markTestSkipped('Independent SQLite host');
        [$rooms,$room,$send,$store,$dir] = $this->prepare($this->peerDatabase());
        $first = $this->payload($room,'friend');
        $this->assertTrue($send('room.join',$first)['ok']);
        $this->confirm = false;
        $this->assertFalse($rooms->redeem($room,'race',$first['attempt'],str_repeat('a',64)));
        $second = $this->payload($room,'other');
        $this->assertTrue($send('room.join',$second)['ok']);
        $this->confirm = true;
        $dir->revoke(self::PEER,$this->now);
        $this->assertFalse($rooms->redeem($room,'race',$second['attempt'],str_repeat('a',64)));
        $this->assertCount(1,$rooms->roster($room)['members']);
    }
}
