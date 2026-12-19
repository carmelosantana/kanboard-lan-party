<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanPartyPilot\Model\PilotSignaling;

final class PilotSignalingTest extends Base
{
    private int $now = 1800000000;
    private array $members = ['blue','green'];
    private int $revision = 1;
    private array $released = [];

    private function broker(): PilotSignaling
    {
        $root = __DIR__.'/../tools/pilot/LanPartyPilot';
        require_once $root.'/Model/PilotSignaling.php';
        require_once $root.'/Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db']->getConnection();
        \Kanboard\Plugin\LanPartyPilot\Schema\version_1($db);
        return new PilotSignaling($db, fn ($id) => $id === 'room' ? [
            'game'=>'direct-race','revision'=>$this->revision,'members'=>$this->members,
        ] : null, function ($id,$player) {
            $this->released[] = [$id,$player];
        }, fn () => $this->now);
    }

    public function testOptionalOperatorStunHasNoImplicitServerOrCredentials(): void
    {
        require_once __DIR__.'/../tools/pilot/LanPartyPilot/Model/PilotSignaling.php';
        $this->assertSame('',PilotSignaling::stun(''));
        $this->assertSame('stun:stun.example.org:3478',PilotSignaling::stun('stun:stun.example.org:3478'));
        foreach (['turn:relay.example:3478','stun:user@example.org:3478','stun:host:0','stun:host:65536',
            'stun:host:3478/path','stun:host:3478?transport=udp','stun:host'] as $bad) {
            $this->assertNull(PilotSignaling::stun($bad));
        }
    }

    public function testConsentBeforeSignalingAndRosterChange(): void
    {
        $broker = $this->broker();
        $attempt = $broker->open('room','blue')['attempt'];
        $this->assertNull($broker->open('room','stranger'));
        $this->assertNull($broker->status('other','blue',$attempt));
        $offer = ['type'=>'offer','sdp'=>'test'];
        $this->assertFalse($broker->send('room','blue',$attempt,$offer));
        $this->assertFalse($broker->vote('room','blue',$attempt,'accept')['authorized']);
        $this->assertFalse($broker->send('room','blue',$attempt,$offer));
        $this->assertNull($broker->vote('room','stranger',$attempt,'accept'));
        $this->assertTrue($broker->vote('room','green',$attempt,'accept')['authorized']);
        $this->assertFalse($broker->send('room','green',$attempt,$offer));
        $this->assertTrue($broker->send('room','blue',$attempt,$offer));
        $this->assertTrue($broker->send('room','blue',$attempt,$offer));
        $this->assertFalse($broker->send('room','blue',$attempt,['type'=>'offer','sdp'=>'changed']));
        $this->assertSame($offer,$broker->receive('room','green',$attempt));
        $this->assertNull($broker->receive('room','stranger',$attempt));
        $this->members = ['blue','yellow'];
        ++$this->revision;
        $this->assertNull($broker->receive('room','green',$attempt));
        $new = $broker->open('room','blue');
        $this->assertNotSame($attempt,$new['attempt']);
        $this->assertSame(0,$new['votes']);
        $this->assertFalse($new['authorized']);
        $this->assertNull($broker->vote('room','blue',$attempt,'accept'));
    }

    public function testDeclineWithdrawalAndTimeout(): void
    {
        $broker = $this->broker();
        foreach (['decline','withdraw','timeout'] as $action) {
            $attempt = $broker->open('room','blue')['attempt'];
            $broker->vote('room','blue',$attempt,'accept');
            $actor = $action === 'withdraw' ? 'blue' : 'green';
            if ($action === 'timeout') {
                $this->now += 60;
                $result = $broker->status('room','blue',$attempt);
            } else {
                $result = $broker->vote('room',$actor,$attempt,$action);
            }
            $this->assertFalse($result['authorized']);
            $this->assertSame($action,$result['closed']);
            $this->assertContains(['room',$actor],$this->released);
            $this->assertFalse($broker->send('room','blue',$attempt,['type'=>'offer','sdp'=>'test']));
            $this->assertNull($broker->vote('room','green',$attempt,'accept'));
            ++$this->revision;
            $this->released = [];
        }
    }
}
