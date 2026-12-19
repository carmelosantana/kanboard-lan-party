<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/FederationHarness.php';

use Kanboard\Plugin\LanParty\Model\{PeerDispatcher, PeerStore, PeerTransport, PeerOutbox};
use KanboardTests\units\Base;

final class PeerTransportTest extends Base
{
    use FederationHarness;
    private const A = 'https://a.example';
    private const B = 'https://b.example';
    private PeerStore $store;
    private PeerDispatcher $peerDispatcher;
    private int $calls = 0;
    private bool $allowed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->container['db']->getConnection();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\LanParty\Schema\version_4($db);
        $this->store = new PeerStore($db);
        $this->store->enroll(self::A, 'g1');
        $this->store->query('UPDATE lanparty_peers SET approved=1');
        $this->peerDispatcher = new PeerDispatcher($this->store, self::B);
        $this->peerDispatcher->register('test.write', fn () => $this->allowed, function (string $peer, array $data) {
            ++$this->calls;
            $this->store->query("INSERT INTO lanparty_peer_games VALUES (?, 'pop', 'https://pub.example/pop', '[]')", [$peer]);
            if (isset($data['interrupt'])) {
                throw new RuntimeException();
            }
            return ['ok' => true];
        });
    }

    protected function tearDown(): void
    {
        // The database is dropped between PostgreSQL cases. Release all PDO owners first.
        unset($this->peerDispatcher, $this->store);
        $this->deliveries = [];
        parent::tearDown();
    }

    private function exchange(array $changes = [], string $peer = self::A): array
    {
        $request = [
            'version'=>1, 'sender'=>self::A, 'recipient'=>self::B, 'generation'=>'g1',
            'operation'=>'test.write', 'operation_id'=>'op1', 'nonce'=>'nonce1',
            'expires_at'=>$this->now + 30, 'payload'=>['value'=>1],
        ];
        return $this->peerDispatcher->receive($peer, json_encode($changes + $request), $this->now);
    }

    public function testAuthorizationPrecedesMutationAndReceiptReplay(): void
    {
        foreach ([['recipient'=>self::A], ['sender'=>self::B], ['generation'=>'old'], ['expires_at'=>$this->now],
                  ['operation'=>'unknown'], ['version'=>2], ['payload'=>str_repeat('a', 524288)]] as $invalid) {
            $this->assertArrayHasKey('error', $this->exchange($invalid));
        }
        $this->assertArrayHasKey('error', $this->exchange([], ''));
        $this->assertSame(0, $this->calls);
        $this->assertSame(['ok'=>true], $this->exchange());
        $this->assertSame('replay', $this->exchange()['error']);
        $this->assertSame(['ok'=>true], $this->exchange(['nonce'=>'nonce2']));
        $this->assertSame('conflict', $this->exchange(['nonce'=>'nonce3','payload'=>['value'=>2]])['error']);
        $this->allowed = false;
        $this->assertSame('forbidden', $this->exchange(['nonce'=>'nonce4'])['error']);
        $this->assertSame(1, $this->calls);
    }

    public function testRollbackAndLostAcknowledgement(): void
    {
        try {
            $this->exchange(['payload'=>['interrupt'=>true]]);
            $this->fail('expected interruption');
        } catch (RuntimeException) {
            $this->assertSame(0, (int) $this->store->query('SELECT COUNT(*) FROM lanparty_peer_games')->fetchColumn());
        }
        $outbox = new PeerOutbox($this->store);
        $outbox->enqueue(self::A, 'g1', 'test.write', ['value'=>1], 'op1', $this->now);
        $attempts = [];
        $send = function ($row) use (&$attempts) {
            $attempts[] = $row['operation_id'];
            $this->exchange(['nonce'=>'n'.count($attempts)]);
            return count($attempts) > 1;
        };
        $outbox->drain($send, $this->now);
        $outbox->drain($send, $this->now + 120);
        $outbox->drain($send, $this->now + 240);
        $this->assertSame(['op1', 'op1'], $attempts);
        $this->assertSame(2, $this->calls);
    }

    public function testRevokedPeerOnlyReceivesTerminalNotice(): void
    {
        $outbox = new PeerOutbox($this->store);
        foreach (['games.list', 'peer.revoke'] as $op) {
            $outbox->enqueue(self::A, 'g1', $op, [], $op, $this->now);
        }
        $this->store->query('UPDATE lanparty_peers SET revoked=1');
        $sent = [];
        $outbox->drain(function ($row) use (&$sent) {
            $sent[] = $row['operation'];
            return true;
        }, $this->now);
        $this->assertSame(['peer.revoke'], $sent);
        $this->assertSame('forbidden', $this->exchange()['error']);
    }

    public function testCanonicalOriginsAndByteBoundary(): void
    {
        foreach (['http://a.example','https://a.example/','https://user@a.example','https://a.example:443',
            'https://a.example?x', 'https://A.example', 'https://a.example#x'] as $origin) {
            $this->assertFalse(PeerTransport::validOrigin($origin), $origin);
        }
        $this->assertTrue(PeerTransport::validOrigin('https://a.example:8443'));
        $this->assertSame('too_large', $this->peerDispatcher->receive(self::A, str_repeat('x', 524289), $this->now)['error']);
        $this->assertSame('bad_request', $this->peerDispatcher->receive(self::A, str_repeat('x', 524288), $this->now)['error']);
    }

    public function testOutboxNeverDeliversOrdinaryTrafficToPendingPeer(): void
    {
        $outbox = new PeerOutbox($this->store);
        $this->store->query('UPDATE lanparty_peers SET approved=0');
        $outbox->enqueue(self::A, 'g1', 'save.write', [], 'write', $this->now);
        $outbox->enqueue(self::A, 'g1', 'peer.approve', [], 'approve', $this->now);
        $outbox->enqueue(self::A, 'old', 'peer.revoke', [], 'old', $this->now);
        $sent = [];
        $outbox->drain(function ($row) use (&$sent) {
            $sent[] = $row['operation'];
            return true;
        }, $this->now, 10);
        $this->assertSame(['peer.approve'], $sent);
    }

    public function testLostRevocationAckCanBeRecovered(): void
    {
        $this->peerDispatcher->register('peer.revoke', fn () => true, function () {
            ++$this->calls;
            $this->store->query('UPDATE lanparty_peers SET revoked=1');
            return ['ok'=>true];
        });
        $this->assertSame(['ok'=>true], $this->exchange(['operation'=>'peer.revoke']));
        $this->assertSame(['ok'=>true], $this->exchange(['operation'=>'peer.revoke','nonce'=>'retry']));
        $this->assertSame(1, $this->calls);
        $this->assertSame('forbidden', $this->exchange(['nonce'=>'other'])['error']);
    }

    public function testRoomInvitationGoesOutEvenWithOlderQueuedWork(): void
    {
        $box = new PeerOutbox($this->store);
        $box->enqueue(self::A,'g1','games.list',[],'earlier',$this->now-1);
        $box->enqueue(self::A,'g1','invite.send',[],'newinvite',$this->now);
        $transport = new PeerTransport(self::B,fn () => ['ok'=>true]);
        $box->onActivity($transport,$this->now,'newinvite');
        $this->assertSame(['earlier'],$this->store->query('SELECT operation_id FROM lanparty_outbox')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testTwoHostsPreserveResponseDataAndDeferDelivery(): void
    {
        $client = DB_DRIVER === 'sqlite' ? new PeerStore($this->peerDatabase()) : $this->store;
        $client->enroll(self::B, 'g1');
        $client->query('UPDATE lanparty_peers SET approved=1');
        $this->peerDispatcher->register('games.list', fn () => true, fn () => ['ok'=>true,'games'=>['pop']]);
        $transport = new PeerTransport(self::A, fn ($peer, $body) => $this->peerDispatcher->receive(self::A, $body, time()));
        $box = new PeerOutbox($client);
        $box->enqueue(self::B, 'g1', 'games.list', [], 'list1', $this->now);
        $row = $client->query('SELECT * FROM lanparty_outbox')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['pop'], $transport->exchange($row)['games']);
        $box->onActivity($transport, $this->now);
        $this->assertSame(0, (int) $client->query('SELECT COUNT(*) FROM lanparty_outbox')->fetchColumn());
        $box->enqueue(self::B, 'g1', 'games.list', [], 'list2', $this->now);
        $box->onActivity(new PeerTransport(self::A, fn () => ['error'=>'conflict']), $this->now);
        $this->assertSame(-1, (int) $client->query('SELECT due_at FROM lanparty_outbox')->fetchColumn());
    }

    public function testListPayloadRejectedBeforeMutation(): void
    {
        $this->assertSame(['error'=>'bad_request'], $this->exchange(['payload'=>['not-an-object']]));
        $this->assertSame(0, $this->calls);
    }

    public function testOutOfOrderDeliveryAfterRevocation(): void
    {
        $this->deliveries[] = fn () => $this->exchange();
        $this->deliveries[] = fn () => $this->store->query('UPDATE lanparty_peers SET revoked=1');
        $this->deliver(1);
        $this->assertSame(['error'=>'forbidden'], $this->deliver(0));
        $this->assertSame(0, $this->calls);
    }

    public function testHandlerFailureRollsBackWithoutFreezingTheFailure(): void
    {
        $this->peerDispatcher->register('test.retry', fn () => true, function () {
            $this->store->query("INSERT INTO lanparty_peer_games VALUES ('b','pop','https://pub.example/pop','[]')");
            return ++$this->calls === 1 ? ['error'=>'unavailable'] : ['ok'=>true];
        });
        $this->assertSame(['error'=>'unavailable'], $this->exchange(['operation'=>'test.retry']));
        $this->assertSame(0, (int) $this->store->query('SELECT COUNT(*) FROM lanparty_peer_games')->fetchColumn());
        $this->assertSame(['ok'=>true], $this->exchange(['operation'=>'test.retry','nonce'=>'another']));
    }

    public function testConcurrentRetriesSerializeThroughTwoConnections(): void
    {
        if (DB_DRIVER !== 'sqlite' || !function_exists('proc_open')) {
            $this->markTestSkipped('Requires SQLite and separate PHP processes');
        }
        $path = tempnam(sys_get_temp_dir(), 'lp-race');
        $seed = new PeerStore($this->peerDatabase('sqlite:'.$path));
        $seed->enroll(self::A, 'g1');
        $seed->query('UPDATE lanparty_peers SET approved=1');
        $worker = <<<'WORKER'
        use Kanboard\Plugin\LanParty\Model\{PeerStore, PeerTransport, PeerDispatcher};
        require 'Model/PeerStore.php';
        require 'Model/PeerTransport.php';
        require 'Model/PeerDispatcher.php';
        $store = new PeerStore(new PDO('sqlite:'.$argv[1]));
        $dispatcher = new PeerDispatcher($store, 'https://b.example');
        $dispatcher->register('test.write', fn () => true, function () use ($store) {
            $store->query("INSERT INTO lanparty_peer_games VALUES ('a','pop','https://publisher.example/pop','[]')");
            return ['ok'=>true];
        });
        echo "ready\n";
        $body = fgets(STDIN);
        echo json_encode($dispatcher->receive('https://a.example', $body, 1800000000));
        WORKER;
        $workers = [];
        try {
            foreach (['one','two'] as $nonce) {
                $process = proc_open([PHP_BINARY, '-r', $worker, $path],
                    [['pipe','r'],['pipe','w']], $pipes, dirname(__DIR__));
                $workers[$nonce] = [$process, $pipes];
                $this->assertSame("ready\n", fgets($pipes[1]));
            }
            foreach ($workers as $nonce => [, $pipes]) {
                fwrite($pipes[0], json_encode(['version'=>1, 'sender'=>self::A, 'recipient'=>self::B,
                    'generation'=>'g1', 'operation'=>'test.write', 'operation_id'=>'same', 'nonce'=>$nonce,
                    'expires_at'=>$this->now+30, 'payload'=>(object) []])."\n");
            }
            foreach ($workers as [, $pipes]) {
                $this->assertSame('{"ok":true}', stream_get_contents($pipes[1]));
            }
            $this->assertSame(1, (int) $seed->query('SELECT COUNT(*) FROM lanparty_peer_games')->fetchColumn());
        } finally {
            foreach ($workers as [$process, $pipes]) {
                fclose($pipes[0]);
                fclose($pipes[1]);
                proc_close($process);
            }
            unlink($path);
        }
    }
}
