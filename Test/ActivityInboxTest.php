<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/FederationHarness.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Plugin\LanParty\Model\{ActivityInbox, Friendship, PeerDirectory, PeerDispatcher, PeerOutbox, PeerStore, PeerTransport, RoomAvailability};
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\LanParty\Controller\{LanPartySocialController, LauncherController};
use Kanboard\Plugin\LanParty\Plugin;
use KanboardTests\units\Base;

final class ActivityInboxTest extends Base
{
    use FederationHarness, EndpointHarness;

    private const A = 'https://a.example';
    private const B = 'https://b.example';
    private const GAME = 'https://games.example/race';

    public function testRoomAuthorizationDefaultsClosed(): void
    {
        $this->assertTrue(class_exists(RoomAvailability::class));
        $this->assertFalse((new RoomAvailability())->joinable(self::B,1,str_repeat('b',64),'room',self::GAME,'v1'));
    }

    private array $nodes = [];
    private bool $offline = false;
    private bool $dropAnswer = false;

    private function pair(): array
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Independent SQLite hosts');
        }
        foreach ([self::A=>self::B, self::B=>self::A] as $host=>$peer) {
            $db = $this->peerDatabase();
            $store = new PeerStore($db);
            $store->query('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)');
            $store->query('INSERT INTO users VALUES (1,1),(2,1)');
            $store->enroll($peer,'gen');
            $store->query('UPDATE lanparty_peers SET approved=1');
            $transport = new PeerTransport($host,function ($dest,$body) use ($host) {
                if ($this->offline) {
                    return ['error'=>'unavailable'];
                }
                $reply = $this->nodes[$dest]['dispatcher']->receive($host,$body,time());
                return $this->dropAnswer && json_decode($body,true)['operation'] === 'invite.answer'
                    ? ['error'=>'unavailable'] : $reply;
            });
            $directory = new PeerDirectory($store,$host,$transport,fn () => ['race'=>[]]);
            $directory->map($peer,'race',self::GAME,['v1','score/1','save/1','save/2']);
            $dispatcher = new PeerDispatcher($store,$host);
            $friends = new Friendship($store,$directory,fn () => $this->now);
            $friends->register($dispatcher);
            $player = $friends->player(1);
            $this->nodes[$host] = compact('friends','player','directory','dispatcher','transport','store');
        }
        return [$this->nodes[self::A],$this->nodes[self::B]];
    }

    private function drain(array $node): void
    {
        (new PeerOutbox($node['store']))->drain([$node['transport'],'exchange'],$this->now,10);
    }

    public function testMutualAuthorizationIsBoundToBothPlayersAndPairing(): void
    {
        $this->assertTrue(class_exists(Friendship::class));
        [$a,$b] = $this->pair();
        $this->assertTrue($a['friends']->request(self::B,1,$b['player']));
        $this->drain($a);
        $this->assertFalse($b['friends']->mutual(self::A,1,$a['player']));
        $this->assertTrue($b['friends']->accept(self::A,1,$a['player']));
        $this->drain($b);
        $this->assertTrue($a['friends']->mutual(self::B,1,$b['player']));
        $this->assertTrue($b['friends']->mutual(self::A,1,$a['player']));
        $this->assertFalse($a['friends']->mutual(self::B,2,$b['player']));
        $this->assertFalse($a['friends']->mutual(self::A,1,$b['player']));
        $this->assertFalse($a['friends']->mutual(self::B,1,$b['friends']->player(2)));
        $a['store']->query("UPDATE lanparty_peers SET generation='again'");
        $this->assertFalse($a['friends']->mutual(self::B,1,$b['player']));
    }

    private bool $hidden = false;
    private bool $open = true;
    private bool $adapter = true;
    private bool $deterministic = true;

    private function social(): array
    {
        [$a,$b] = $this->pair();
        foreach ($this->nodes as $host=>&$node) {
            $inbox = new ActivityInbox($node['store'],$node['directory'],$node['friends'],
                new RoomAvailability(fn ($peer,$user,$player,$room) => $room === 'lobby' && $this->open,
                    fn () => $host === self::B && !$this->adapter ? null : ['game_id'=>self::GAME,'protocol'=>'v1']),
                fn ($slug) => ['scoring'=>['ruleset'=>'1','modes'=>[['id'=>'solo']],'deterministic'=>$this->deterministic]],
                fn ($id) => $this->hidden,fn () => $this->now);
            $inbox->register($node['dispatcher']);
            $node['inbox'] = $inbox;
        }
        $this->assertTrue($a['friends']->request(self::B,1,$b['player']));
        $this->assertTrue($b['friends']->request(self::A,1,$a['player']));
        $this->drain($a);
        $this->drain($b);
        return [$this->nodes[self::A],$this->nodes[self::B]];
    }

    public function testPresencePrivacyAndExpiry(): void
    {
        $this->assertTrue(class_exists(ActivityInbox::class));
        [$a,$b] = $this->social();
        $activity = $a['inbox'];
        $read = fn ($id = 1) => $b['inbox']->presence(self::A,$id,$a['player']);
        $this->assertFalse($activity->refresh(1,'race'));
        $this->assertNull($read());
        $activity->settings(1,true,false);
        $this->assertTrue($activity->refresh(1,'race','lobby','v1'));
        $this->assertNull($read(2));
        $this->assertSame(['game_id'=>self::GAME,'status'=>'joinable','room'=>'lobby','protocol'=>'v1'],$read());
        $this->open = false;
        $this->now += 59;
        $this->assertSame(['game_id'=>self::GAME,'status'=>'playing'],$read());
        $this->now++;
        $this->assertNull($read());
        $activity->refresh(1,'race');
        $this->hidden = true;
        $this->assertNull($read());
        $this->hidden = false;
        $activity->settings(1,true,true);
        $this->assertFalse($activity->refresh(1,'race'));
        $this->assertNull($read());
        $activity->settings(1,true,false);
        $this->assertNull($read());
        $activity->refresh(1,'race');
        $this->offline = true;
        $this->assertNull($read());
    }

    private function challenge(): array
    {
        return ['game_id'=>self::GAME,'protocol'=>'v1','ruleset'=>'1','mode'=>'solo',
            'level'=>'2','seed'=>'42','deadline'=>$this->now+90];
    }

    public function testOfflineDeliveryAndLiveEligibility(): void
    {
        [$a,$b] = $this->social();
        $sender = $a['inbox'];
        $recipient = $b['inbox'];
        $room = ['game_id'=>self::GAME,'protocol'=>'v1','room'=>'lobby'];
        $this->assertNull($sender->send(self::B,2,$b['player'],$room));
        $this->offline = true;
        $id = $sender->send(self::B,1,$b['player'],$room);
        $this->assertNotNull($id);
        $challenge = $this->challenge();
        $cid = $sender->send(self::B,1,$b['player'],$challenge);
        $this->assertNotNull($cid);
        $this->drain($a);
        $this->assertSame([],$recipient->pending(1));
        $this->now += 60;
        $this->offline = false;
        $this->drain($a);
        $this->assertCount(2,$recipient->pending(1));
        $this->assertSame([],$recipient->pending(2));
        $this->offline = true;
        $this->assertSame([],$recipient->pending(1));
        $this->assertNull($recipient->answer(1,$id,true));
        $this->offline = false;
        $this->open = false;
        $this->assertNull($sender->send(self::B,1,$b['player'],$room));
        $this->assertNull($recipient->answer(1,$id,true));
        $this->assertSame([$cid],array_keys($recipient->pending(1)));
        $this->now += 30;
        $this->assertSame([],$recipient->pending(1));
        $this->assertNull($recipient->answer(1,$cid,true));
    }

    public function testChallengeRequiresMatchingDeterministicRulesAtBothEnds(): void
    {
        [$a,$b] = $this->social();
        $offer = $this->challenge();
        $this->adapter = false;
        $this->assertSame(['v1'],$b['inbox']->challengeProtocols(self::A,'race',['score/1','save/2','v1']));
        $this->adapter = true;
        foreach (['score/1','save/1','save/2'] as $service) {
            $this->assertNull($a['inbox']->send(self::B,1,$b['player'],['protocol'=>$service]+$offer));
        }
        foreach (['game_id'=>'https://other.example','protocol'=>'v2','mode'=>'race','ruleset'=>'2',
            'level'=>'','seed'=>'<>','deadline'=>$this->now,'extra'=>'bad'] as $field=>$value) {
            $this->assertNull($a['inbox']->send(self::B,1,$b['player'],[$field=>$value]+$offer));
        }
        $id = $a['inbox']->send(self::B,1,$b['player'],$offer);
        $this->deterministic = false;
        $this->drain($a);
        $this->assertSame([],$b['inbox']->pending(1));
        $this->assertNull($b['inbox']->answer(1,$id,true));
        $this->assertNull($a['inbox']->send(self::B,1,$b['player'],$offer));
        $this->deterministic = true;
        $this->now = $offer["deadline"];
        $offer = $this->challenge();
        $id = $a['inbox']->send(self::B,1,$b['player'],$offer);
        $this->drain($a);
        $this->assertSame($offer,$b['inbox']->answer(1,$id,true)['offer']);
        $this->assertSame($offer,$b["inbox"]->challenge(1,"race",$id));
        $this->assertNull($b["inbox"]->challenge(2,"race",$id));
        $this->assertNull($b["inbox"]->challenge(1,"wrong",$id));
        $this->assertSame([],$a['inbox']->pending(1));
        $this->assertSame([],$b['inbox']->pending(1));
    }

    public function testBlockCancelsBothWaysAndPreBlockDeliveryNeverRevives(): void
    {
        $this->revocation(true);
    }

    public function testUnfriendCancelsBothWaysAndPreRemovalDeliveryNeverRevives(): void
    {
        $this->revocation(false);
    }

    private function revocation(bool $block): void
    {
        [$a,$b] = $this->social();
        $done = $a['inbox']->send(self::B,1,$b['player'],$this->challenge());
        $this->drain($a);
        $this->assertNotNull($b['inbox']->answer(1,$done,true));
        $a['inbox']->send(self::B,1,$b['player'],$this->challenge());
        $b['inbox']->send(self::A,1,$a['player'],$this->challenge());
        $this->drain($a);
        $this->drain($b);
        $this->assertCount(2,$a['inbox']->pending(1));
        $this->assertCount(2,$b['inbox']->pending(1));
        $id = $b['inbox']->send(self::A,1,$a['player'],$this->challenge());
        $late = $b['store']->query('SELECT * FROM lanparty_outbox WHERE operation_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        $this->offline = true;
        $this->assertTrue($a['friends']->remove(self::B,1,$b['player'],$block));
        $this->assertSame([],$a['inbox']->pending(1));
        $this->assertNull($a['inbox']->send(self::B,1,$b['player'],$this->challenge()));
        $this->drain($a);
        $this->offline = false;
        $this->now += 60;
        $this->drain($a);
        $this->assertSame([],$b['inbox']->pending(1));
        if ($block) {
            $this->assertFalse($a['friends']->request(self::B,1,$b['player']));
            $this->assertTrue($a['friends']->unblock(self::B,1,$b['player']));
        }
        $this->assertTrue($a['friends']->request(self::B,1,$b['player']));
        $this->drain($a);
        $this->assertTrue($b['friends']->accept(self::A,1,$a['player']));
        $this->drain($b);
        $this->assertTrue($a['friends']->mutual(self::B,1,$b['player']));
        $this->assertSame('forbidden',$b['transport']->exchange($late)['error']);
        foreach ([$a,$b] as $node) {
            $this->assertSame([],$node['inbox']->pending(1));
            $this->assertSame('accepted',$node['store']->query('SELECT state FROM lanparty_invites WHERE invite_id=?',[$done])->fetchColumn());
            $this->assertSame(0,(int) $node['store']->query("SELECT COUNT(*) FROM lanparty_invites WHERE state='pending'")->fetchColumn());
        }
    }

    public function testCancelBeforeSendAndRoomClosure(): void
    {
        [$a,$b] = $this->social();
        $room = ['game_id'=>self::GAME,'protocol'=>'v1','room'=>'lobby'];
        $id = $a['inbox']->send(self::B,1,$b['player'],$room);
        $late = $a['store']->query('SELECT * FROM lanparty_outbox WHERE operation_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        $this->assertFalse($a['inbox']->cancel(2,$id));
        $this->assertTrue($a['inbox']->cancel(1,$id));
        $this->drain($a);
        $a['transport']->exchange($late);
        $this->assertSame([],$b['inbox']->pending(1));
        $id = $a['inbox']->send(self::B,1,$b['player'],$room);
        $this->drain($a);
        $this->assertCount(1,$b['inbox']->pending(1));
        $a['inbox']->cancelRoom('lobby');
        $this->assertNull($b['inbox']->answer(1,$id,true));
        $this->drain($a);
        $this->assertSame([],$b['inbox']->pending(1));
    }

    public function testSocialFormAndGameRefreshRequireSessionPostAndReusableCsrf(): void
    {
        (new Plugin($this->container))->initialize();
        $this->setUpEndpoints();
        $this->post(['command'=>'settings','user_id'=>'1','enabled'=>'1']);
        $this->container['response']->expects($this->once())->method('html')->with($this->callback(function ($html) {
            return str_contains($html,'name="csrf_token"') && str_contains($html,'Appear Offline')
                && str_contains($html,'lanparty-social.js');
        }));
        (new LanPartySocialController($this->container))->update();
        $this->assertEquals(1,$this->container['lanpartyInbox']->preferences(2)['enabled']);
        $this->assertEquals(0,$this->container['lanpartyInbox']->preferences(1)['enabled']);
        $this->post(['command'=>'refresh','slug'=>'arcade']);
        (new LanPartySocialController($this->container))->update();
        $this->assertTrue($this->captured['data']['ok']);
        $this->get(['command'=>'settings']);
        foreach (['get','csrf','session'] as $failure) {
            if ($failure === 'csrf') {
                $this->post(['command'=>'settings','csrf_token'=>null]);
            } elseif ($failure === 'session') {
                $this->post(['command'=>'settings']);
                $this->container['userSession']->initialize(['id'=>0,'username'=>'guest','role'=>'app-user']);
            }
            try {
                (new LanPartySocialController($this->container))->update();
                $this->fail($failure);
            } catch (AccessForbiddenException) {
                $this->assertEquals(1,$this->container['lanpartyInbox']->preferences(2)['enabled']);
            }
        }
    }

    public function testLauncherLinksAndOptedInPlayHeartbeat(): void
    {
        $old = getenv('LANPARTY_ORIGIN');
        putenv('LANPARTY_ORIGIN='.self::A);
        try {
            (new Plugin($this->container))->initialize();
            $this->setUpEndpoints();
            $this->container['lanpartyInbox']->settings(2,true,false);
            foreach (['index','game'] as $page) {
                $this->get(['slug'=>'arcade']);
                $this->container['response']->expects($this->once())->method('html')->with($this->callback(function ($html) use ($page) {
                    $this->assertStringContainsString('LanPartySocialController',$html);
                    if ($page === 'game') {
                        $this->assertStringContainsString('data-lp-social=',$html);
                        $this->assertStringContainsString('lanparty-social.js',$html);
                    }
                    return true;
                }));
                (new LauncherController($this->container))->$page();
            }
        } finally {
            putenv($old === false ? 'LANPARTY_ORIGIN' : 'LANPARTY_ORIGIN='.$old);
        }
    }

    public function testFreshRequestOvertakingRemovalRequiresNewConsent(): void
    {
        [$a,$b] = $this->social();
        $a['friends']->remove(self::B,1,$b['player']);
        $a['friends']->request(self::B,1,$b['player']);
        $send = function ($operation) use ($a) {
            $row = $a['store']->query('SELECT * FROM lanparty_outbox WHERE operation=?',[$operation])->fetch(PDO::FETCH_ASSOC);
            $this->assertTrue($a['transport']->exchange($row)['ok']);
        };
        $send('friend.request');
        $this->assertFalse($b['friends']->mutual(self::A,1,$a['player']));
        $this->assertTrue($b['friends']->accept(self::A,1,$a['player']));
        $this->drain($b);
        $send('friend.remove');
        $this->assertTrue($b['friends']->mutual(self::A,1,$a['player']));
        $this->assertSame($a['friends']->generation(self::B,1,$b['player']),$b['friends']->generation(self::A,1,$a['player']));
    }

    public function testClosedBeforeDeliveryAndDeclinedOffersNeverAppear(): void
    {
        [$a,$b] = $this->social();
        $room = ['game_id'=>self::GAME,'protocol'=>'v1','room'=>'lobby'];
        $a['inbox']->send(self::B,1,$b['player'],$room);
        $this->open = false;
        $this->drain($a);
        $this->assertSame([],$b['inbox']->pending(1));
        $id = $a['inbox']->send(self::B,1,$b['player'],$this->challenge());
        $this->drain($a);
        $this->assertNotNull($b['inbox']->answer(1,$id,false));
        $this->assertSame([],$a['inbox']->pending(1));
        $this->assertSame([],$b['inbox']->pending(1));
        $this->assertNull($b['inbox']->answer(1,$id,true));
    }

    public function testMissingRecipientAdapterHidesRoomAndPreventsAcceptance(): void
    {
        [$a,$b] = $this->social();
        $a['inbox']->settings(1,true,false);
        $a['inbox']->refresh(1,'race','lobby','v1');
        $id = $a['inbox']->send(self::B,1,$b['player'],['game_id'=>self::GAME,'protocol'=>'v1','room'=>'lobby']);
        $this->drain($a);
        $this->assertCount(1,$b['inbox']->pending(1));
        $this->adapter = false;
        $this->assertSame('playing',$b['inbox']->presence(self::A,1,$a['player'])['status']);
        $this->assertSame([],$b['inbox']->pending(1));
        $this->assertNull($b['inbox']->answer(1,$id,true));
    }

    public function testAnswerCanBeRetriedAfterLosingTheAcknowledgment(): void
    {
        [$a,$b] = $this->social();
        $offer = $this->challenge();
        $id = $a['inbox']->send(self::B,1,$b['player'],$offer);
        $this->drain($a);
        $this->dropAnswer = true;
        $this->assertNull($b['inbox']->answer(1,$id,true));
        $this->dropAnswer = false;
        $this->assertSame([],$a['inbox']->pending(1));
        $this->assertNull($b['inbox']->answer(1,$id,false));
        $this->assertNotNull($b['inbox']->answer(1,$id,true));
        $this->assertSame($offer,$b['inbox']->challenge(1,'race',$id));
    }
}
