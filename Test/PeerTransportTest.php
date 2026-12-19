<?php
require_once __DIR__.'/FederationHarness.php';

use Kanboard\Plugin\LanParty\Model\{PeerDispatcher, PeerStore, PeerTransport, PeerOutbox};
use PHPUnit\Framework\TestCase;

final class PeerTransportTest extends TestCase
{
    use FederationHarness;
    private const A = 'https://a.example';
    private const B = 'https://b.example';
    private PeerStore $store;
    private PeerDispatcher $dispatcher;
    private int $calls = 0;
    private bool $allowed = true;

    protected function setUp(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite in-process exchange');
        }
        $this->store = new PeerStore($this->peerDatabase());
        $this->store->enroll(self::A, 'g1');
        $this->store->query('UPDATE lanparty_peers SET approved=1');
        $this->dispatcher = new PeerDispatcher($this->store, self::B);
        $this->dispatcher->register('test.write', fn () => $this->allowed, function (string $peer, array $data) {
            ++$this->calls;
            $this->store->query("INSERT INTO lanparty_peer_games VALUES (?, 'pop', 'https://pub.example/pop', '[]')", [$peer]);
            if (isset($data['interrupt'])) {
                throw new RuntimeException();
            }
            return ['ok' => true];
        });
    }

    private function exchange(array $changes = [], string $peer = self::A): array
    {
        $request = [
            'version'=>1, 'sender'=>self::A, 'recipient'=>self::B, 'generation'=>'g1',
            'operation'=>'test.write', 'operation_id'=>'op1', 'nonce'=>'nonce1',
            'expires_at'=>$this->now + 30, 'payload'=>['value'=>1],
        ];
        return $this->dispatcher->receive($peer, json_encode($changes + $request), $this->now);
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
}
