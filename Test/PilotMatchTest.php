<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanPartyPilot\Model\PilotMatch;

final class PilotMatchTest extends Base
{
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
