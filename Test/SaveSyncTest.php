<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/FederationHarness.php';

use Kanboard\Plugin\LanParty\Model\{IdentityLink, PeerDirectory, PeerDispatcher, PeerStore, PeerTransport, SaveSync};
use Kanboard\Plugin\LanParty\Schema;
use KanboardTests\units\Base;

final class SaveSyncTest extends Base
{
    use FederationHarness;
    private const A = 'https://a.example';
    private const B = 'https://b.example';
    private const GAME = 'https://games.example/arcade';
    private array $nodes = [];
    private bool $offline = false;
    private string $link;
    private ?Closure $beforeUpload = null;

    public function testOverlappingChoicesHaveOnlyOneWinner(): void
    {
        foreach ($this->nodes as $node) {
            $node['sync']->allow($node['peer'],1,$node['slug'],true);
        }
        $guest = $this->nodes[self::B]['sync'];
        $this->edit(self::A,'{}');
        $this->edit(self::B,'[]');
        $token = $guest->sync(self::A,1,'ball')['choice'];
        $other = null;
        $this->beforeUpload = function () use ($guest,$token,&$other) {
            $other = $guest->sync(self::A,1,'ball','home',$token);
        };
        $first = $guest->sync(self::A,1,'ball','local',$token);
        $this->assertSame(['ok'=>true],$first);
        $this->assertSame(['error'=>'conflict'],$other);
        $this->assertSame('[]',$this->data(self::A));
        $this->assertSame('[]',$this->data(self::B));
    }

    public function testRawBoundaryFormatAndAtomicDraft(): void
    {
        $this->nodes[self::A]['sync']->allow(self::B,1,'pop',true);
        $dir = $this->nodes[self::B]['dir'];
        $payload = ['link_id'=>$this->link,'game_id'=>self::GAME,'format'=>'save/1','base_revision'=>'0'];
        $exact = '"'.str_repeat('x',65534).'"';
        $reply = $dir->request(self::A,'save.write',$payload+['data'=>$exact]);
        $this->assertTrue($reply['ok']);
        $payload['base_revision'] = $reply['revision'];
        $this->assertSame('too_large',$dir->request(self::A,'save.write',$payload+['data'=>'"'.str_repeat('x',65535).'"'])['error']);
        $this->assertSame('forbidden',$dir->request(self::A,'save.write',['format'=>'save/2','data'=>'[]']+$payload)['error']);
        $this->assertSame('conflict',$dir->request(self::A,'save.write',['base_revision'=>'0','data'=>'[]']+$payload)['error']);
        $this->assertSame($exact,$this->data(self::A));
        $this->edit(self::B,'{}');
        $this->nodes[self::B]['store']->query("CREATE TRIGGER interrupted BEFORE INSERT ON lanparty_save_versions
            BEGIN SELECT RAISE(ABORT,'write interrupted'); END");
        try {
            $this->edit(self::B,'[]');
            $this->fail('interrupted draft should roll back');
        } catch (PDOException) {
            $this->assertSame('{}',$this->data(self::B));
        }
    }

    public function testOnlyOneResolutionCanCommitAndHomeCanWin(): void
    {
        foreach ($this->nodes as $node) {
            $node['sync']->allow($node['peer'],1,$node['slug'],true);
        }
        $guest = $this->nodes[self::B]['sync'];
        $this->edit(self::A,'{}');
        $this->edit(self::B,'[]');
        $tab1 = $guest->sync(self::A,1,'ball');
        $tab2 = $guest->sync(self::A,1,'ball');
        $this->assertTrue($guest->sync(self::A,1,'ball','home',$tab1['choice'])['ok']);
        $this->assertSame('conflict',$guest->sync(self::A,1,'ball','local',$tab2['choice'])['error']);
        $this->assertSame('{}',$this->data(self::B));
        $this->nodes[self::B]['identity']->unlink(self::A,1,$this->link);
        $this->assertSame('forbidden',$guest->sync(self::A,1,'ball')['error']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Independent SQLite hosts');
        }
        foreach ([self::A=>'pop', self::B=>'ball'] as $origin=>$slug) {
            $pdo = $this->peerDatabase();
            $store = new PeerStore($pdo);
            $store->query('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, is_active INTEGER)');
            $store->query("INSERT INTO users VALUES (1,?,1)", [$slug]);
            Schema\version_1($pdo);
            $peer = $origin === self::A ? self::B : self::A;
            $store->enroll($peer, 'gen');
            $store->query('UPDATE lanparty_peers SET approved=1');
            $transport = new PeerTransport($origin, function ($to,$body) use ($origin) {
                if ($this->beforeUpload && json_decode($body,true)['operation'] === 'save.write') {
                    ($this->beforeUpload)();
                }
                return $this->offline ? ['error'=>'unavailable'] : $this->nodes[$to]['dispatcher']->receive($origin,$body,time());
            });
            $dir = new PeerDirectory($store,$origin,$transport,fn () => [$slug=>[]]);
            $dir->map($peer,$slug,self::GAME,['save/1']);
            $dispatcher = new PeerDispatcher($store,$origin);
            $identity = new IdentityLink($store,$dir,fn () => $this->now);
            $identity->register($dispatcher);
            $this->nodes[$origin] = compact('store','dir','dispatcher','identity','slug','peer');
        }
        $home = $this->nodes[self::A]['identity'];
        $guest = $this->nodes[self::B]['identity'];
        $one = ['id'=>1,'at'=>$this->now,'session'=>'one'];
        $two = ['id'=>1,'at'=>$this->now,'session'=>'two'];
        $offer = $home->begin(self::B,$one);
        $this->link = $offer['link_id'];
        $guest->claim(self::A,$two,$offer['code']);
        $this->assertTrue($home->confirm(self::B,$one,$this->link));
        $this->assertTrue($guest->confirm(self::A,$two,$this->link));
        foreach ($this->nodes as $origin=>$node) {
            $sync = new SaveSync($node['store'],$node['dir'],$node['identity']);
            $sync->register($node['dispatcher']);
            $this->nodes[$origin]['sync'] = $sync;
        }
    }

    private function edit(string $origin, string $json): void
    {
        $node = $this->nodes[$origin];
        $node['store']->transaction(fn () => SaveSync::replace($node['store'], 1, $node['slug'], $json));
    }

    private function data(string $origin): string
    {
        return $this->nodes[$origin]['store']->query('SELECT data FROM lanparty_saves')->fetchColumn();
    }

    public function testGrantOfflineConflictAndStaleChoice(): void
    {
        $home = $this->nodes[self::A]['sync'];
        $guest = $this->nodes[self::B]['sync'];
        $this->edit(self::A,'{"a":1}');
        $this->assertTrue($guest->allow(self::A,1,'ball',true));
        $this->assertSame('forbidden',$guest->sync(self::A,1,'ball')['error']);
        $this->assertTrue($home->allow(self::B,1,'pop',true));
        $this->assertTrue($guest->sync(self::A,1,'ball')['ok']);
        $this->assertSame('{"a":1}',$this->data(self::B));
        $this->offline = true;
        $this->edit(self::B,'{"a":2}');
        $this->assertSame('unavailable',$guest->sync(self::A,1,'ball')['error']);
        $this->edit(self::A,'{"a":3}');
        $this->offline = false;
        $conflict = $guest->sync(self::A,1,'ball');
        $this->assertSame('conflict',$conflict['error']);
        $this->assertSame('{"a":2}',$this->data(self::B));
        $this->assertSame('{"a":3}',$this->data(self::A));
        $this->edit(self::A,'{"a":4}');
        $this->assertSame('conflict',$guest->sync(self::A,1,'ball','local',$conflict['choice'])['error']);
        $this->assertSame('{"a":4}',$this->data(self::A));
        $fresh = $guest->sync(self::A,1,'ball');
        $this->assertTrue($guest->sync(self::A,1,'ball','local',$fresh['choice'])['ok']);
        $this->assertSame('{"a":2}',$this->data(self::A));
        $this->assertSame('conflict',$guest->sync(self::A,1,'ball','home',$fresh['choice'])['error']);
        $this->assertTrue($home->allow(self::B,1,'pop',false));
        $this->assertSame('forbidden',$guest->sync(self::A,1,'ball')['error']);
    }
}
