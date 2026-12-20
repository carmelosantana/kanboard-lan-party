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

    public function testPrivateOriginLiteralsAndLocalHostnamesRejectedByDefault(): void
    {
        foreach ([
            'https://localhost',
            'https://localhost:8443',
            'https://peer.localhost',
            'https://127.0.0.1',
            'https://10.0.0.1',
            'https://169.254.169.254',
            'https://100.64.0.1',
            'https://93.184.216.34',
            'https://[::1]',
            'https://0177.0.0.1',
            'https://2130706433',
            'https://0x7f000001',
            'https://redis',
            'https://peer.local',
            'https://peer.internal',
            'https://peer.localdomain',
            'https://peer.home.arpa',
        ] as $origin) {
            $this->assertFalse(PeerTransport::validOrigin($origin, ''), $origin);
        }
        // Explicit valid CIDR opt-in allows private-LAN DNS suffixes, but still rejects literals, single-label, and localhost
        $this->assertTrue(PeerTransport::validOrigin('https://peer.internal', '100.64.0.0/10'));
        $this->assertTrue(PeerTransport::validOrigin('https://peer.local:8443', '192.168.1.0/24'));
        foreach (['https://localhost', 'https://peer.localhost', 'https://10.0.0.1', 'https://100.64.0.1', 'https://redis'] as $stillBlocked) {
            $this->assertFalse(PeerTransport::validOrigin($stillBlocked, '100.64.0.0/10'), $stillBlocked);
        }
        // Invalid or wildcard CIDRs do not activate opt-in
        $this->assertFalse(PeerTransport::validOrigin('https://peer.internal', '0.0.0.0/0,::/0,not-a-cidr'));
    }

    public function testPermittedIpPolicyAndExplicitCidrOptIn(): void
    {
        foreach ([
            '127.0.0.1', '127.255.255.254', '10.0.0.1', '172.16.0.1', '192.168.1.1',
            '169.254.169.254', '100.64.0.1', '100.127.255.254', '0.0.0.0', '192.0.2.1',
            '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '240.0.0.1', '255.255.255.255',
            '::1', '::', 'fc00::1', 'fd7a:115c:a1e0::1', 'fe80::1', 'ff02::1',
            '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:169.254.169.254', '::ffff:100.64.0.1',
            '::127.0.0.1', '::ffff:0:127.0.0.1', 'fec0::1',
            '64:ff9b::127.0.0.1', '64:ff9b:1::1', '100::1', '2001:db8::1', '2001::1', '2002:7f00:1::1',
            'not-an-ip',
        ] as $blocked) {
            $this->assertFalse(PeerTransport::isPermittedIp($blocked, ''), $blocked);
        }
        foreach (['93.184.216.34', '1.1.1.1', '2606:2800:220:1:248:1893:25c8:1946', '::ffff:93.184.216.34'] as $public) {
            $this->assertTrue(PeerTransport::isPermittedIp($public, ''), $public);
        }
        // Tailscale CIDR opt-in permits 100.64.0.0/10 and fd7a:115c:a1e0::/48 while still blocking loopback/metadata/RFC1918
        $tailscale = '100.64.0.0/10, fd7a:115c:a1e0::/48';
        $this->assertTrue(PeerTransport::isPermittedIp('100.100.5.10', $tailscale));
        $this->assertTrue(PeerTransport::isPermittedIp('::ffff:100.100.5.10', $tailscale));
        $this->assertTrue(PeerTransport::isPermittedIp('fd7a:115c:a1e0::42', $tailscale));
        foreach (['127.0.0.1', '169.254.169.254', '10.0.0.1', '192.168.1.1', '::1', 'fe80::1', 'fd00::1'] as $stillBlocked) {
            $this->assertFalse(PeerTransport::isPermittedIp($stillBlocked, $tailscale), $stillBlocked);
        }
        // Wildcards and overbroad prefixes in opt-in are ignored
        $this->assertFalse(PeerTransport::isPermittedIp('127.0.0.1', '0.0.0.0/0,0.0.0.0/7,::/0,::/6'));
        // Single-IP allowlist pins only that host
        $this->assertTrue(PeerTransport::isPermittedIp('10.20.30.40', '10.20.30.40'));
        $this->assertFalse(PeerTransport::isPermittedIp('10.20.30.41', '10.20.30.40'));
    }

    public function testResolvePinBlocksRebindingAndPinsValidatedAddresses(): void
    {
        $this->assertSame(
            'peer.example:443:93.184.216.34',
            PeerTransport::resolvePin('https://peer.example', fn () => ['93.184.216.34'], '')
        );
        $this->assertSame(
            'peer.example:8443:[2606:2800:220:1:248:1893:25c8:1946],93.184.216.34',
            PeerTransport::resolvePin(
                'https://peer.example:8443',
                fn () => ['2606:2800:220:1:248:1893:25c8:1946', '::ffff:93.184.216.34', '93.184.216.34'],
                ''
            )
        );
        foreach ([
            [],
            ['127.0.0.1'],
            ['10.0.0.1'],
            ['100.64.0.1'],
            ['93.184.216.34', '127.0.0.1'],
            ['::ffff:169.254.169.254'],
            ['not-an-ip'],
        ] as $ips) {
            $this->assertNull(PeerTransport::resolvePin('https://peer.example', fn () => $ips, ''));
        }
        $this->assertSame(
            'peer.internal:8443:100.100.5.10',
            PeerTransport::resolvePin('https://peer.internal:8443', fn () => ['100.100.5.10'], '100.64.0.0/10')
        );
        $this->assertNull(
            PeerTransport::resolvePin('https://peer.internal:8443', fn () => ['100.100.5.10', '127.0.0.1'], '100.64.0.0/10')
        );
    }

    public function testExchangeBlocksDisallowedDnsBeforeConnecting(): void
    {
        $row = ['peer' => self::A, 'generation' => 'g1', 'operation' => 'games.list', 'operation_id' => 'op1', 'payload' => '{}'];
        $called = 0;
        $blocked = new PeerTransport(self::B, function () use (&$called) {
            ++$called;
            return ['ok' => true];
        }, fn () => ['127.0.0.1']);
        $this->assertSame(['error' => 'unavailable'], $blocked->exchange($row));
        $this->assertSame(0, $called);

        $mixed = new PeerTransport(self::B, function () use (&$called) {
            ++$called;
            return ['ok' => true];
        }, fn () => ['93.184.216.34', '10.0.0.1']);
        $this->assertSame(['error' => 'unavailable'], $mixed->exchange($row));
        $this->assertSame(0, $called);

        $allowed = new PeerTransport(self::B, function () use (&$called) {
            ++$called;
            return ['ok' => true];
        }, fn () => ['93.184.216.34']);
        $this->assertSame(['ok' => true], $allowed->exchange($row));
        $this->assertSame(1, $called);

        // Environment variable LANPARTY_ALLOWED_PEER_CIDRS opts in Tailscale/LAN peers end-to-end
        $prevCidrsEnv = getenv('LANPARTY_ALLOWED_PEER_CIDRS');
        putenv('LANPARTY_ALLOWED_PEER_CIDRS=100.64.0.0/10');
        try {
            $tailscalePeer = new PeerTransport(self::B, function () use (&$called) {
                ++$called;
                return ['ok' => true];
            }, fn () => ['100.100.5.10']);
            $this->assertSame(['ok' => true], $tailscalePeer->exchange(['peer' => 'https://peer.internal'] + $row));
            $this->assertSame(2, $called);

            $stillBlockedLoopback = new PeerTransport(self::B, function () use (&$called) {
                ++$called;
                return ['ok' => true];
            }, fn () => ['127.0.0.1']);
            $this->assertSame(['error' => 'unavailable'], $stillBlockedLoopback->exchange(['peer' => 'https://peer.internal'] + $row));
            $this->assertSame(2, $called);
        } finally {
            putenv($prevCidrsEnv === false ? 'LANPARTY_ALLOWED_PEER_CIDRS' : 'LANPARTY_ALLOWED_PEER_CIDRS='.$prevCidrsEnv);
        }

        // Real cURL path never touches a live loopback socket when DNS resolves to 127.0.0.1
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server !== false) {
            stream_set_blocking($server, false);
            $port = (int) parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
            $prevCert = getenv('LANPARTY_CLIENT_CERT');
            $prevKey = getenv('LANPARTY_CLIENT_KEY');
            $prevCidrs = getenv('LANPARTY_ALLOWED_PEER_CIDRS');
            putenv('LANPARTY_CLIENT_CERT=/dev/null');
            putenv('LANPARTY_CLIENT_KEY=/dev/null');
            putenv('LANPARTY_ALLOWED_PEER_CIDRS=');
            try {
                $real = new PeerTransport(self::B, null, fn () => ['127.0.0.1']);
                $result = $real->exchange(['peer' => 'https://rebind.example:'.$port] + $row);
                $this->assertSame(['error' => 'unavailable'], $result);
                $this->assertFalse(@stream_socket_accept($server, 0));
            } finally {
                putenv($prevCert === false ? 'LANPARTY_CLIENT_CERT' : 'LANPARTY_CLIENT_CERT='.$prevCert);
                putenv($prevKey === false ? 'LANPARTY_CLIENT_KEY' : 'LANPARTY_CLIENT_KEY='.$prevKey);
                putenv($prevCidrs === false ? 'LANPARTY_ALLOWED_PEER_CIDRS' : 'LANPARTY_ALLOWED_PEER_CIDRS='.$prevCidrs);
                fclose($server);
            }
        }
    }

    public function testExchangeIgnoresEnvironmentProxyAndKeepsDnsPin(): void
    {
        $proxy = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($proxy === false || $probe === false) {
            if ($proxy !== false) {
                fclose($proxy);
            }
            if ($probe !== false) {
                fclose($probe);
            }
            $this->markTestSkipped('Requires local loopback TCP sockets');
        }
        stream_set_blocking($proxy, false);
        $proxyPort = (int) parse_url('tcp://'.stream_socket_get_name($proxy, false), PHP_URL_PORT);
        $closedTargetPort = (int) parse_url('tcp://'.stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);

        $vars = ['LANPARTY_CLIENT_CERT', 'LANPARTY_CLIENT_KEY', 'LANPARTY_ALLOWED_PEER_CIDRS',
            'HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'];
        $prev = [];
        foreach ($vars as $var) {
            $prev[$var] = getenv($var);
        }
        putenv('LANPARTY_CLIENT_CERT=/dev/null');
        putenv('LANPARTY_CLIENT_KEY=/dev/null');
        putenv('LANPARTY_ALLOWED_PEER_CIDRS=127.0.0.1/32');
        foreach (['HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'] as $proxyVar) {
            putenv($proxyVar.'=http://127.0.0.1:'.$proxyPort);
        }
        try {
            $row = ['peer' => 'https://peer.example:'.$closedTargetPort, 'generation' => 'g1',
                'operation' => 'games.list', 'operation_id' => 'op-proxy', 'payload' => '{}'];
            $transport = new PeerTransport(self::B, null, fn () => ['127.0.0.1']);
            $this->assertSame(['error' => 'unavailable'], $transport->exchange($row));
            $conn = @stream_socket_accept($proxy, 0);
            if ($conn !== false) {
                fclose($conn);
            }
            $this->assertFalse($conn, 'Outbound exchange must not connect through environment proxy');
        } finally {
            foreach ($prev as $var => $val) {
                putenv($val === false ? $var : $var.'='.$val);
            }
            fclose($proxy);
        }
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
