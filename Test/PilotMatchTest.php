<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanPartyPilot\Model\PilotMatch;

final class PilotMatchTest extends Base
{

    public function testChallengeUsesAcceptedSeedAndNeverStartsAfterDeadline(): void
    {
        $game = $this->match();
        $room = ['room_id'=>'r1','owner_id'=>1,'slug'=>'turn-race','game_id'=>'https://publisher.example/turn'];
        $game->challenge('r1',['seed'=>'trip.72','deadline'=>time()+90]);
        $this->assertTrue($game->admit($room,['attempt'=>'first']));
        $pdo = $this->container['db']->getConnection();
        $this->assertSame('trip.72',$pdo->query("SELECT seed FROM lanparty_pilot_matches WHERE match_id='first'")->fetchColumn());
        $room['room_id'] = 'r2';
        $game->challenge('r2',['seed'=>'trip.73','deadline'=>time()-1]);
        $this->assertFalse($game->admit($room,['attempt'=>'second']));
    }
    public function testAdapterConfirmsOnceAndKeepsFinalResultForBothPlayers(): void
    {
        $game = $this->match();
        $room = ['room_id'=>'room1','owner_id'=>1,'slug'=>'turn-race','game_id'=>'https://publisher.example/turn'];
        $seat = ['attempt'=>'guest1','state'=>'held'];
        $this->assertTrue($game->admit($room,$seat));
        $this->assertNull($game->completed('room1'));
        $this->assertFalse($game->finish($room,['attempt'=>'guest1']));
        $state = $game->state('guest1','guest1');
        while ($state['winner'] === null) {
            $turn = $state['turn'];
            $state = $game->move('guest1',$turn%2 ? 'guest1' : 'owner:1',$turn,$turn%2 ? 1 : 3);
        }
        $this->assertFalse($game->finish($room,['attempt'=>'other']));
        $this->assertTrue($game->finish($room,['attempt'=>'guest1']));
        $game->release($room,$seat);
        $finish = $this->match()->completed('room1');
        $this->assertSame(['owner:1','guest1'],$finish['members']);
        $this->assertSame(0,$finish['state']['winner']);
        $this->assertSame(1000,$game->result('guest1','owner:1')['score']);
    }
    public function testPilotSessionCannotMoveAcrossRoomsOrImpersonateTheOtherPlayer(): void
    {
        $game = $this->match();
        $this->assertTrue($game->create('round1','turn-race','seed',['owner:1','guest1']));
        $this->assertTrue($game->create('round2','turn-race','seed',['owner:1','guest2']));
        require_once __DIR__.'/../tools/pilot/LanPartyPilot/Model/PilotSession.php';
        $session = new \Kanboard\Plugin\LanPartyPilot\Model\PilotSession();
        $session->admit('room1','turn-race','guest1');
        $roster = ['game'=>'turn-race','members'=>['owner:1','guest1'],'revision'=>3];
        $this->assertSame('guest1',$session->member('room1',$roster,0));
        $this->assertNull($session->member('room2',$roster,0));
        $this->assertNull($session->member('room1',['game'=>'direct-race']+$roster,0));
        $this->assertNull($session->member('room1',['members'=>['owner:1','guest2']]+$roster,0));
        $this->assertSame('owner:1',$session->member('room2',$roster,1));
        $this->assertNull($session->member('room2',$roster,2));
        $session->forget('room1');
        $this->assertNull($session->member('room1',$roster,0));
    }

    public function testDirectMovesNeedMatchingSubmissionsFromBothSeats(): void
    {
        $game = $this->match();
        $game->create('race','direct-race','seed',['blue','green']);
        $this->assertNull($game->direct('race','stranger',0,3));
        $this->assertNull($game->direct('race','blue',0,4));
        $this->assertSame(0,$game->direct('race','blue',0,3)['turn']);
        $this->assertSame(0,$game->direct('race','blue',0,3)['turn']);
        $this->assertNull($game->direct('race','green',0,1));
        $this->assertSame(0,$game->state('race','green')['turn']);
        $this->assertSame(1,$game->direct('race','green',0,3)['turn']);
        $this->assertSame(1,$game->direct('race','blue',0,3)['turn']);
        $this->assertSame(1,$game->direct('race','blue',1,2)['turn']);
        $this->assertSame(2,$game->direct('race','green',1,2)['turn']);
        $this->assertSame([3,2],$game->state('race','blue')['positions']);
        $this->assertNull($game->result('race','blue'));
    }

    public function testPilotIsOptInAndBothGamesLaunchThroughTheirOwnController(): void
    {
        $root = __DIR__.'/../tools/pilot/LanPartyPilot';
        require_once $root.'/Plugin.php';
        require_once $root.'/Controller/PilotMatchController.php';
        (new \Kanboard\Plugin\LanParty\Plugin($this->container))->initialize();
        $this->assertEmpty(array_filter($this->container['lanpartyGames'],fn ($g) => $g['plugin']==='LanPartyPilot'));
        $this->container['lanpartyGames'] = [];
        (new \Kanboard\Plugin\LanPartyPilot\Plugin($this->container))->initialize();
        $registry = new \Kanboard\Plugin\LanParty\Model\GameRegistry($this->container,dirname($root));
        $games = $registry->all();
        $this->assertCount(2,$games);
        foreach (['turn-race','direct-race'] as $slug) {
            $this->assertTrue($games[$slug]['launch_out']);
            $this->assertTrue($games[$slug]['scoring']['shared']);
            $this->assertTrue($games[$slug]['scoring']['deterministic']);
            $this->assertSame('LanPartyPilot',$games[$slug]['launch']['plugin']);
            $this->assertSame($slug.'/1',$this->container['lanpartyAdapters'][$slug]->protocol);
        }
        $this->assertNotSame($games['turn-race']['launch']['action'],$games['direct-race']['launch']['action']);
    }
    private function match(): PilotMatch
    {
        $root = __DIR__.'/../tools/pilot/LanPartyPilot';
        require_once $root.'/Model/PilotMatch.php';
        require_once $root.'/Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db']->getConnection();
        \Kanboard\Plugin\LanPartyPilot\Schema\version_1($db);
        return new PilotMatch($db);
    }

    public function testTurnsAreScopedOrderedAndRetryableAcrossReload(): void
    {
        $game = $this->match();
        $this->assertTrue($game->create('room1','turn-race','stage7',['amy','river']));
        $this->assertFalse($game->create('room1','turn-race','stage2',['amy','other']));
        $this->assertNull($game->state('room1','outsider'));
        $this->assertNull($game->move('room1','river',0,1));
        $this->assertNull($game->move('room1','amy',1,1));
        $this->assertNull($game->move('room1','amy',0,4));
        $step = $game->move('room1','amy',0,3);
        $this->assertSame(1,$step['turn']);
        $this->assertSame([3,0],$step['positions']);
        $this->assertSame($step,$this->match()->move('room1','amy',0,3));
        $this->assertNull($game->move('room1','amy',0,1));
        $this->assertSame(2,$game->move('room1','river',1,2)['turn']);
        $this->assertSame([3,2],$game->state('room1','amy')['positions']);
        $this->assertSame(0,(int) $this->container['db']->getConnection()->query('SELECT count(*) FROM lanparty_pilot_messages')->fetchColumn());
    }

    public function testFinishIsAuthoritativeAndBoundToTheExactRoster(): void
    {
        $game = $this->match();
        foreach (['turn-race','direct-race'] as $slug) {
            $game->create($slug,$slug,'stage7',['amy','river']);
            $state = $game->state($slug,'river');
            $this->assertNull($game->result($slug,'amy'));
            for ($turn=0; $turn<30 && $state['winner'] === null; ++$turn) {
                $state = $game->move($slug, $turn%2 ? 'river' : 'amy', $turn, $turn%2 ? 1 : 3);
            }
            $this->assertSame(0,$state['winner']);
            $this->assertNull($game->move($slug,'river',$state['turn'],3));
            $this->assertSame($state,$game->move($slug,'amy',$state['turn']-1,3));
            $this->assertNull($game->result($slug,'other'));
            $this->assertSame(1000,$game->result($slug,'amy')['score']);
            $this->assertSame($game->result($slug,'amy'),$this->match()->result($slug,'amy'));
            $this->assertSame(900,$game->result($slug,'river')['score']);
            $this->assertSame($game->state('turn-race','amy')['target'],$state['target']);
        }
    }
}
