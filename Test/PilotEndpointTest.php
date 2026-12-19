<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanParty\Model\{GameRegistry,PeerDirectory,PeerTransport,PeerDispatcher,RoomService};
use Kanboard\Plugin\LanPartyPilot\Controller\PilotMatchController;

final class PilotEndpointTest extends Base
{
    use EndpointHarness;

    private function requestGame(string $room,string $cmd,array $fields = []): array
    {
        $this->post(['room'=>$room,'command'=>$cmd]+$fields);
        (new PilotMatchController($this->container))->action();
        return $this->captured['data'];
    }

    public function testBothPilotsUseScopedSessionsAndPublishOnlyValidatedFinishes(): void
    {
        $root = __DIR__.'/../tools/pilot/LanPartyPilot';
        foreach (['Plugin','Controller/PilotMatchController','Model/PilotMatch','Model/PilotSession','Model/PilotSignaling',
            'Schema/'.ucfirst(DB_DRIVER)] as $file) {
            require_once $root.'/'.$file.'.php';
        }
        $c = $this->container;
        (new \Kanboard\Plugin\LanParty\Plugin($c))->initialize();
        $this->setUpEndpoints();
        \Kanboard\Plugin\LanPartyPilot\Schema\version_1($c['db']->getConnection());
        $c['lanpartyGames'] = [];
        (new \Kanboard\Plugin\LanPartyPilot\Plugin($c))->initialize();
        $c['gameRegistry'] = new GameRegistry($c,dirname($root));
        $store = $c['lanpartyPeers'];
        $host = 'https://a.example';
        $peer = 'https://b.example';
        $store->enroll($peer,'gen');
        $store->query('UPDATE lanparty_peers SET approved=1');
        $dir = $c['lanpartyDirectory'] = new PeerDirectory($store,$host,new PeerTransport($host),fn () => $c['gameRegistry']->all());
        $rooms = $c['lanpartyRooms'] = new RoomService($store,$dir,fn () => 'friends',fn ($slug) => $c['lanpartyAdapters'][$slug]);
        $dispatcher = new PeerDispatcher($store,$host);
        $rooms->register($dispatcher);
        $sender = new PeerTransport($peer,fn ($to,$body) => $dispatcher->receive($peer,$body,time()));
        $this->assertSame('forbidden',$this->requestGame(str_repeat('a',32),'status')['error']);
        foreach (['turn-race','direct-race'] as $slug) {
            $direct = $slug === 'direct-race';
            $id = 'https://games.example/'.$slug;
            $dir->map($peer,$slug,$id,[$slug.'/1','score/1','save/1']);
            $room = $rooms->create(2,$slug,$id,$slug.'/1','race',2);
            $this->assertNull($this->requestGame($room,'status')['state']);
            $reserve = function ($player) use ($room,$sender,$host,$slug,$id) {
                $attempt = bin2hex(random_bytes(16));
                $proof = bin2hex(random_bytes(32));
                $reply = $sender->exchange(['peer'=>$host,'operation'=>'room.join','operation_id'=>$attempt,'generation'=>'gen',
                    'payload'=>json_encode(['room'=>$room,'player'=>str_repeat($player,64),'attempt'=>$attempt,
                        'proof_hash'=>hash('sha256',$proof),'game_id'=>$id,'protocol'=>$slug.'/1'])]);
                $this->assertTrue($reply['ok']);
                return [$attempt,$proof];
            };
            [$attempt,$proof] = $reserve('b');
            $entry = $direct ? 'directEntry' : 'turnEntry';
            $this->post(compact('room','attempt','proof'));
            $c['response']->expects($this->once())->method('redirect')->with(
                $this->callback(fn ($url) => str_contains($url,$room) && !str_contains($url,$proof) && !str_contains($url,$attempt)));
            (new PilotMatchController($c))->$entry();
            $this->assertFalse($rooms->redeem($room,$slug,$attempt,$proof));
            $this->get(compact('room'));
            unset($c['template']);
            $c['template'] = $this->createMock(\Kanboard\Core\Template::class);
            $c['template']->expects($this->once())->method('render')->with('LanPartyPilot:play',
                $this->callback(fn ($data) => $data['seat'] === 1 && $data['room'] === $room))->willReturn('guest');
            $c['response']->expects($this->once())->method('html')->with('guest');
            (new PilotMatchController($c))->$entry();
            $c['pilotSession']->forget($room);
            try {
                (new PilotMatchController($c))->$entry();
                $this->fail('Room ID alone cannot reopen a guest page');
            } catch (\Kanboard\Core\Controller\AccessForbiddenException) {
                $this->assertNull($c['pilotSession']->member($room,$rooms->roster($room),0));
            }
            $owner = $this->requestGame($room,'status');
            $this->assertSame(0,$owner['state']['turn']);
            $fields = [];
            if ($direct) {
                $fields = ['attempt'=>$owner['consent']['attempt']];
                $this->assertArrayHasKey('error',$this->requestGame($room,'move',$fields+['turn'=>'0','step'=>'3']));
                $this->assertFalse($this->requestGame($room,'vote',$fields+['answer'=>'accept'])['consent']['authorized']);
                $c['pilotSession']->admit($room,$slug,$attempt);
                $this->assertSame('decline',$this->requestGame($room,'vote',$fields+['answer'=>'decline'])['consent']['closed']);
                $this->assertSame(['owner:2'],$rooms->roster($room)['members']);
                $c['pilotSession']->forget($room);
                [$attempt,$proof] = $reserve('c');
                $this->assertTrue($rooms->redeem($room,$slug,$attempt,$proof));
                $owner = $this->requestGame($room,'status');
                $this->assertNotSame($fields['attempt'],$owner['consent']['attempt']);
                $this->assertSame(0,$owner['consent']['votes']);
                $fields = ['attempt'=>$owner['consent']['attempt']];
                $this->assertFalse($this->requestGame($room,'vote',$fields+['answer'=>'accept'])['consent']['authorized']);
                $c['pilotSession']->admit($room,$slug,$attempt);
                $this->assertTrue($this->requestGame($room,'vote',$fields+['answer'=>'accept'])['consent']['authorized']);
            }
            $state = $owner['state'];
            for ($turn=0;$turn<20 && $state['winner'] === null;$turn++) {
                $move = $fields + ['turn'=>(string) $turn,'step'=>$turn%2 ? '1':'3'];
                foreach ($direct ? [0,1] : [$turn%2] as $seat) {
                    if ($seat) {
                        $c['pilotSession']->admit($room,$slug,$attempt);
                    } else {
                        $c['pilotSession']->forget($room);
                    }
                    $reply = $this->requestGame($room,'move',$move);
                    $this->assertTrue($reply['ok'],json_encode($reply));
                    $state = $reply['state'];
                }
            }
            $this->assertSame(0,$state['winner']);
            $this->assertSame($state,$this->requestGame($room,'status')['state']);
            $this->assertSame(1,(int) $store->query('SELECT COUNT(*) FROM lanparty_scores WHERE game_slug=?',[$slug])->fetchColumn());
            $this->assertNotEmpty($store->query('SELECT data FROM lanparty_saves WHERE game_slug=?',[$slug])->fetchColumn());
        }
    }
}
