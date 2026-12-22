<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Plugin\LanParty\Model\{GameRegistry, PeerDirectory, PeerDispatcher, PeerReads, PeerTransport, SharedBoard};
use Kanboard\Plugin\LanParty\Controller\{LanPartyIdentityController, LanPartyPeersController, LauncherController, ScoresController};
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\LanParty\Plugin;
use KanboardTests\units\Base;

final class SharedBoardTest extends Base
{
    use EndpointHarness { tearDown as private tearDownEndpoints; }

    private const A = 'https://a.example';
    private const B = 'https://b.example';
    private const GAME = 'https://studio.example/games/arcade';
    private const BOARD = ['game_id'=>self::GAME,'ruleset'=>'1','mode'=>'','list'=>'humans'];
    private PeerDispatcher $peerDispatcher;
    private SharedBoard $board;
    private array $game;
    private array $asked = [];
    private array $folders = [];

    protected function tearDown(): void
    {
        unset($this->peerDispatcher,$this->board);
        foreach ($this->folders as $folder) {
            array_map('unlink',glob($folder.'/*'));
            @rmdir($folder);
        }
        $this->tearDownEndpoints();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $c = $this->container;
        (new Plugin($c))->initialize();
        $this->setUpEndpoints();
        $game = $c['gameRegistry']->get('arcade');
        $game['scoring']['shared'] = true;
        $registry = $this->createMock(GameRegistry::class);
        $this->game = $game;
        $registry->method('all')->willReturnCallback(fn () => ['arcade'=>$this->game]);
        $registry->method('get')->willReturnCallback(fn ($slug) => $slug === 'arcade' ? $this->game : null);
        unset($c['gameRegistry']);
        $c['gameRegistry'] = $registry;
        $store = $c['lanpartyPeers'];
        $store->enroll(self::B,'gen');
        $store->query('UPDATE lanparty_peers SET approved=1');
        $c['lanpartyDirectory'] = new PeerDirectory($store,self::A,new PeerTransport(self::A),fn () => $registry->all());
        $c['lanpartyDirectory']->map(self::B,'arcade',self::GAME,['score/1']);
        $this->peerDispatcher = new PeerDispatcher($store,self::A);
        $c['lanpartyIdentity']->register($this->peerDispatcher);
        $this->board = $c['lanpartySharedBoard'];
        $this->board->register($this->peerDispatcher);
    }

    private function send(string $op, array $payload, string $peer = self::B): array
    {
        $transport = new PeerTransport($peer,fn ($to,$body) => $this->peerDispatcher->receive($peer,$body,time()));
        return $transport->exchange(['peer'=>self::A,'generation'=>'gen','operation'=>$op,
            'operation_id'=>bin2hex(random_bytes(16)),'payload'=>json_encode($payload)]);
    }

    private function report(string $ref, array $fields = []): array
    {
        return $fields + self::BOARD + ['run_ref'=>$ref,'score'=>1000,'finished_at'=>100,'name'=>'Amy',
            'local_player'=>str_repeat('b',32),'link_id'=>null,'eligible'=>true,'trust'=>'server','attestation'=>null];
    }

    public function testLinkedPlayerKeepsOneStandingPerHostAndVerificationPerRun(): void
    {
        $identity = $this->container['lanpartyIdentity'];
        $session = ['id'=>2,'at'=>time(),'session'=>'home'];
        $offer = $identity->begin(self::B,$session);
        $this->assertTrue($this->send('link.begin',['code'=>$offer['code'],'username'=>'river'])['ok']);
        $this->assertTrue($identity->confirm(self::B,$session,$offer['link_id']));
        $this->assertTrue($this->send('link.confirm',['link_id'=>$offer['link_id']])['ok']);
        $this->board->allow(2,self::GAME,true);
        $this->container['lanpartyScores']->record('arcade',2,900,['run_ref'=>'finish']);
        $local = $this->board->top(self::BOARD);
        $this->assertCount(1,$local);
        $this->board->verify($local[0]['id'],'replay-a');
        $report = $this->report('finish',['link_id'=>$offer['link_id']]);
        $first = $this->send('score.report',$report);
        $this->assertTrue($first['ok']);
        $this->assertSame($first,$this->send('score.report',$report));
        $this->assertSame(['error'=>'conflict'],$this->send('score.report',['score'=>7]+$report));
        $rows = $this->send('score.list',self::BOARD)['rows'];
        $this->assertSame([self::B,self::A],array_column($rows,'origin'));
        $this->assertSame([1000,900],array_column($rows,'score'));
        $this->assertSame([false,true],array_column($rows,'verified'));
        $this->assertSame([1,2],array_column($rows,'rank'));
        $store = $this->container['lanpartyPeers'];
        $this->assertSame(1,(int) $store->query('SELECT COUNT(DISTINCT player_id) FROM lanparty_shared_results')->fetchColumn());
        $this->assertSame(2,(int) $store->query('SELECT COUNT(*) FROM lanparty_shared_results')->fetchColumn());
    }

    public function testOnlyCompatibleEligibleServerReportsReachTheBoard(): void
    {
        foreach ([
            ['trust'=>'client'], ['eligible'=>false], ['eligible'=>1], ['origin'=>self::A], ['verified'=>true],
            ['list'=>'other'], ['mode'=>'unknown'], ['ruleset'=>'old'], ['score'=>1001], ['score'=>'1'],
            ['run_ref'=>' '], ['link_id'=>[]], ['name'=>null], ['finished_at'=>'100'], ['local_player'=>null],
            ['game_id'=>self::GAME.'/other'], ['attestation'=>['issuer'=>self::A]],
        ] as $i=>$change) {
            $reply = $this->send('score.report',$this->report('invalid-'.$i,$change));
            $this->assertArrayHasKey('error',$reply,json_encode($change));
        }
        $this->assertSame([],$this->board->top(self::BOARD));
        $this->assertArrayHasKey('error',$this->send('score.list',['mode'=>[]]+self::BOARD));
        $this->assertArrayHasKey('error',$this->send('score.list',['game_id'=>self::GAME]));
        $this->container['lanpartyDirectory']->map(self::B,'arcade',self::GAME,['save/1']);
        $this->assertSame(['error'=>'forbidden'],$this->send('score.report',$this->report('unmapped')));
        $this->assertSame(['error'=>'forbidden'],$this->send('score.list',self::BOARD));
    }

    public function testOnlyConsentedServerFinishesAreQueuedAndOptOutCancelsPendingDeliveries(): void
    {
        $c = $this->container;
        $queued = fn () => $c['lanpartyPeers']->query("SELECT payload FROM lanparty_outbox WHERE operation='score.report'")
            ->fetchAll(PDO::FETCH_COLUMN);
        $scores = $c['lanpartyScores'];
        $scores->record('arcade',2,7,['run_ref'=>'default']);
        $this->assertSame([],$queued());
        $this->assertTrue($this->board->allow(2,self::GAME,true));
        (new \Kanboard\Plugin\LanParty\Model\ScoreModel($c))->submit(
            $c['gameRegistry']->get('arcade'),2,700,null,null,['trust'=>'server'],time()+60);
        $scores->record('arcade',2,8,['run_ref'=>'disabled','eligible'=>false]);
        $scores->record('arcade',2,9,['run_ref'=>'old','season'=>'0']);
        $scores->record('arcade',1,10,['run_ref'=>'other-user']);
        $this->assertSame([],$queued());
        $scores->record('arcade',2,11,['run_ref'=>'ok','meta'=>['private'=>true]]);
        $scores->record('arcade',2,12,['run_ref'=>'ok']);
        $this->assertCount(1,$queued());
        $payload = json_decode($queued()[0],true);
        $this->assertSame('ok',$payload['run_ref']);
        $this->assertArrayNotHasKey('meta',$payload);
        $this->assertNull($payload['link_id']);
        $this->assertSame([11],array_column($this->board->top(self::BOARD),'score'));
        $this->assertTrue($this->board->allow(2,self::GAME,false));
        $scores->record('arcade',2,13,['run_ref'=>'off']);
        $this->assertSame([],$queued());
        $this->assertSame([11],array_column($this->board->top(self::BOARD),'score'));
        $this->assertSame(700,$scores->best('arcade',2));
    }

    public function testOnlyTheAuthenticatedScopedVerifierCanAttestAndRemovalDropsItsBadges(): void
    {
        $proof = ['game_id'=>self::GAME,'ruleset'=>'1','evidence_ref'=>'match:42'];
        $send = fn ($ref,$score,$changes) => $this->send('score.report',$this->report($ref,[
            'score'=>$score,'attestation'=>$changes+$proof,
        ]));
        $this->assertArrayHasKey('ok',$send('untrusted',10,[]));
        $this->assertFalse($this->board->top(self::BOARD)[0]['verified']);
        $this->board->setVerifier(self::B,self::GAME,'1',true);
        $this->assertFalse($this->board->top(self::BOARD)[0]['verified']);
        foreach ([['ruleset'=>'2'],['game_id'=>self::GAME.'/other']] as $i=>$changes) {
            $this->assertTrue($send('wrong-'.$i,20+$i,$changes)['ok']);
            $this->assertFalse($this->board->top(self::BOARD)[0]['verified']);
        }
        $this->assertTrue($send('approved',30,[])['ok']);
        $this->assertTrue($this->board->top(self::BOARD)[0]['verified']);
        $this->board->setVerifier(self::B,self::GAME,'1',false);
        $this->assertFalse($this->board->top(self::BOARD)[0]['verified']);
        $this->board->setVerifier(self::B,self::GAME,'1',true);
        $this->assertFalse($this->board->top(self::BOARD)[0]['verified']);
        $this->assertTrue($send('another',40,[])['ok']);
        $this->assertTrue($this->board->top(self::BOARD)[0]['verified']);
        $this->send('score.report',$this->report('better'));
        $this->assertFalse($this->board->top(self::BOARD)[0]['verified']);
        $audit = $this->container['lanpartyPeers']->query("SELECT issuer,evidence_ref FROM lanparty_shared_results
            WHERE run_ref='approved'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['issuer'=>self::B,'evidence_ref'=>'match:42'],$audit);
    }

    public function testServerAttestationTravelsOnlyWithItsRunAndDoesNotSelfVerify(): void
    {
        $this->board->allow(2,self::GAME,true);
        $attestation = ['game_id'=>self::GAME,'ruleset'=>'1','evidence_ref'=>'backend-42'];
        $this->container['lanpartyScores']->record('arcade',2,900,['run_ref'=>'backend','attestation'=>$attestation]);
        $payload = $this->container['lanpartyPeers']->query("SELECT payload FROM lanparty_outbox WHERE operation='score.report'")
            ->fetchColumn();
        $this->assertSame($attestation,json_decode($payload,true)['attestation']);
        $this->assertFalse($this->board->top(self::BOARD)[0]['verified']);
    }

    public function testLowOrderModesListsEarliestTiesAndRulesetPinnedUtcWindow(): void
    {
        $this->game['scoring']['order'] = 'low';
        $this->game['scoring']['modes'] = [['id'=>'solo'],['id'=>'race']];
        $board = ['mode'=>'race']+self::BOARD;
        foreach ([
            ['a',20,100,[]],['a',22,105,[]],['b',20,110,[]],['c',20,109,[]],
            ['d',1,99,[]],['e',2,111,[]],['f',3,100,['list'=>'bots']],['f',4,101,['mode'=>'solo']],
        ] as $i=>[$player,$score,$time,$changes]) {
            $report = $this->report('ref-'.$i,$changes+['local_player'=>str_repeat($player,32),'name'=>$player,
                'score'=>$score,'finished_at'=>$time]+$board);
            $this->assertTrue($this->send('score.report',$report)['ok']);
        }
        $this->assertSame(['d','e','a','c','b'],array_column($this->board->top($board),'name'));
        $event = $board+['starts_at'=>100,'ends_at'=>111];
        $reply = $this->send('score.list',$event);
        $this->assertArrayHasKey('rows',$reply);
        $this->assertSame(['a','c','b'],array_column($reply['rows'],'name'));
        $this->assertSame([],$this->board->top(['ruleset'=>'2']+$event));
        $this->assertSame([3],array_column($this->board->top(['list'=>'bots']+$event),'score'));
        $this->assertSame([4],array_column($this->board->top(['mode'=>'solo']+$event),'score'));
        $this->assertArrayHasKey('error',$this->send('score.list',$board+['starts_at'=>100]));
        $this->assertArrayHasKey('error',$this->send('score.list',['ends_at'=>100]+$event));
    }

    public function testRateLimitCountsNewRunsPerSenderUsingReceiptTime(): void
    {
        for ($i=0; $i<60; $i++) {
            $this->assertTrue($this->send('score.report',$this->report('run-'.$i))['ok']);
        }
        $this->assertTrue($this->send('score.report',$this->report('run-0'))['ok']);
        $this->assertSame(['error'=>'rate_limited'],$this->send('score.report',$this->report('limit',['finished_at'=>1])));
        $other = 'https://c.example';
        $store = $this->container['lanpartyPeers'];
        $store->enroll($other,'gen');
        $store->query('UPDATE lanparty_peers SET approved=1 WHERE peer=?',[$other]);
        $this->container['lanpartyDirectory']->map($other,'arcade',self::GAME,['score/1']);
        $this->assertTrue($this->send('score.report',$this->report('limit'),$other)['ok']);
        $store->query('UPDATE lanparty_shared_results SET received_at=?',[time()-60]);
        $this->assertTrue($this->send('score.report',$this->report('limit',['finished_at'=>1]))['ok']);
    }

    public function testReportQueuesModerationAndDelistingRestoresThePriorBestWithoutDeletingEvidence(): void
    {
        $this->send('score.report',$this->report('prior',['score'=>300]));
        $run = $this->report('best');
        $reply = $this->send('score.report',$run);
        $this->board->reportAbuse($reply['id'],2);
        $this->assertSame(2,(int) $this->board->moderation()[0]['reported_by']);
        $this->assertSame(1000,$this->board->top(self::BOARD)[0]['score']);
        $this->board->delist($reply['id']);
        $this->assertSame($reply,$this->send('score.report',$run));
        $this->assertSame([300],array_column($this->send('score.list',self::BOARD)['rows'],'score'));
        $this->assertSame(['prior'],array_column($this->board->moderation(),'run_ref'));
    }

    private function renderPage(string $controller, string $method = 'index'): string
    {
        $html = '';
        $response = $this->createMock(\Kanboard\Core\Http\Response::class);
        $response->method('html')->willReturnCallback(function ($output) use (&$html) {
            $html = $output;
        });
        $this->container['response'] = $response;
        (new $controller($this->container))->$method();
        return $html;
    }

    public function testIdentityScreenControlsSharingWithoutARequiredLinkOrSaveGrant(): void
    {
        $this->get([]);
        $html = $this->renderPage(LanPartyIdentityController::class);
        $this->assertStringContainsString('Share my eligible server scores for Arcade',$html);
        $this->assertStringContainsString('Shared score reporting is off',$html);
        $fields = ['command'=>'score.allow','game_id'=>self::GAME];
        $this->post($fields+['enabled'=>'1']);
        $this->assertStringNotContainsString('Shared score reporting is off',
            $this->renderPage(LanPartyIdentityController::class,'update'));
        $this->post($fields);
        $this->assertStringContainsString('Shared score reporting is off',
            $this->renderPage(LanPartyIdentityController::class,'update'));
    }

    public function testSharedViewIsSeparateEscapedAndReportsAsTheSignedInPlayer(): void
    {
        $reply = $this->send('score.report',$this->report('shown',['name'=>'<River>']));
        $this->get([]);
        $local = $this->renderPage(ScoresController::class);
        $this->assertStringContainsString('Shared standings',$local);
        $this->assertStringNotContainsString('&lt;River&gt;',$local);
        $this->get(['shared'=>'1']);
        $html = $this->renderPage(ScoresController::class);
        foreach (['Reported by '.self::B,'Server-reported','Report run','&lt;River&gt;'] as $text) {
            $this->assertStringContainsString($text,$html);
        }
        $this->assertStringNotContainsString('Current season',$html);
        $fields = ['command'=>'score.abuse','run_id'=>$reply['id'],'user_id'=>'1'];
        $this->post($fields+['csrf_token'=>null]);
        try {
            $this->renderPage(ScoresController::class);
            $this->fail('Missing CSRF token must not report a run');
        } catch (AccessForbiddenException) {
            $this->assertNull($this->board->moderation()[0]['reported_by']);
        }
        $this->post($fields);
        $this->renderPage(ScoresController::class);
        $this->assertSame(2,(int) $this->board->moderation()[0]['reported_by']);
    }

    /** Answer score.list as peer B's own board. Null means B is unreachable. */
    private function peerAnswers(?array $rows): void
    {
        $registry = $this->container['gameRegistry'];
        unset($this->container['lanpartyDirectory'],$this->container['lanpartySharedBoard'],$this->container['lanpartyPeerReads']);
        $this->folders[] = $folder = sys_get_temp_dir().'/peer-reads-'.bin2hex(random_bytes(6));
        $this->container['lanpartyPeerReads'] = new PeerReads($folder);
        $this->asked = [];
        $this->container['lanpartyDirectory'] = new PeerDirectory($this->container['lanpartyPeers'],self::A,
            new PeerTransport(self::A,function ($to,$body) use ($rows) {
                $this->asked[] = json_decode($body,true);
                return $rows === null ? ['error'=>'unavailable'] : ['ok'=>true,'rows'=>$rows];
            }),fn () => $registry->all());
        $this->container['lanpartySharedBoard'] = fn ($c) => new SharedBoard($c);
        $this->board = $this->container['lanpartySharedBoard'];
    }

    private static function peerRow(array $fields = []): array
    {
        return $fields+['rank'=>1,'id'=>str_repeat('a',64),'origin'=>'https://c.example','name'=>'Cyd','score'=>950,
            'finished_at'=>100,'verified'=>true];
    }

    public function testAPeersBoardIsReadLiveAndEveryRowIsChecked(): void
    {
        $this->peerAnswers([
            self::peerRow(['rank'=>7]),
            self::peerRow(['name'=>"bad\nname"]),
            self::peerRow(['score'=>PHP_INT_MAX]),
            self::peerRow(['origin'=>'javascript:alert(1)']),
            self::peerRow(['id'=>'x']),
            self::peerRow(['verified'=>'yes']),
            'not a row',
            self::peerRow(['id'=>str_repeat('b',64),'name'=>'Dee','score'=>900,'verified'=>false,'extra'=>'dropped']),
        ]);
        $rows = $this->board->peerBoard(self::B,self::BOARD,10);
        $this->assertSame([1,2],array_column($rows,'rank'));
        $this->assertSame(['Cyd','Dee'],array_column($rows,'name'));
        $this->assertSame([true,false],array_column($rows,'verified'));
        $this->assertArrayNotHasKey('extra',$rows[1]);
        $this->assertSame('score.list',$this->asked[0]['operation']);
        $this->assertEquals(self::BOARD,$this->asked[0]['payload']);
        $this->assertCount(1,$this->board->peerBoard(self::B,self::BOARD,1));
        $this->assertCount(1,$this->asked,'A repeat read reuses the answer');
    }

    public function testAPeersBoardIsOnlyAskedForWithAnActiveMapping(): void
    {
        $this->peerAnswers([self::peerRow()]);
        $this->assertNull($this->board->peerBoard('https://c.example',self::BOARD,10));
        $this->assertNull($this->board->peerBoard(self::B,['mode'=>'other']+self::BOARD,10));
        $this->container['lanpartyDirectory']->map(self::B,'arcade',self::GAME,['save/1']);
        $this->assertNull($this->board->peerBoard(self::B,self::BOARD,10));
        $this->assertSame([],$this->asked);
        $this->container['lanpartyDirectory']->map(self::B,'arcade',self::GAME,['score/1']);
        $this->peerAnswers(null);
        $this->assertNull($this->board->peerBoard(self::B,self::BOARD,10));
        $this->assertCount(1,$this->asked);
    }

    public function testGamePageShowsLocalFirstAndASharedView(): void
    {
        $this->peerAnswers([self::peerRow(['name'=>'<Cyd>']),
            self::peerRow(['id'=>str_repeat('b',64),'name'=>'Dee','score'=>900,'verified'=>false])]);
        $this->container['lanpartyScores']->record('arcade',2,611,['run_ref'=>'mine']);
        $this->get(['slug'=>'arcade']);
        $local = $this->renderPage(LauncherController::class,'game');
        $this->assertStringContainsString('<td data-col="score">611</td>',$local);
        $this->assertStringNotContainsString('Cyd',$local);
        $this->assertSame([],$this->asked,'Opening the game page never waits for a peer');

        $this->get(['slug'=>'arcade','view'=>'shared','period'=>'week']);
        $html = $this->renderPage(LauncherController::class,'game');
        $this->assertCount(1,$this->asked);
        foreach (['&lt;Cyd&gt;','Dee','Reported by https://c.example','>Verified by b.example</span>','>Server-reported</span>',
            'This board belongs to b.example',
            '<td data-col="score">950</td>'] as $text) {
            $this->assertStringContainsString($text,$html);
        }
        $this->assertStringNotContainsString('<Cyd>',$html);
        $this->assertStringNotContainsString('<td data-col="score">611</td>',$html);
        $this->assertStringContainsString('stay on this server',$html,'A player who has not shared is told so');
        $document = \Dom\HTMLDocument::createFromString($html,LIBXML_NOERROR);
        $links = [];
        foreach ($document->querySelectorAll('nav[data-slot="segmented"]') as $nav) {
            foreach ($nav->querySelectorAll('a') as $link) {
                parse_str(parse_url($link->getAttribute('href'),PHP_URL_QUERY),$params);
                $links[$nav->getAttribute('aria-label')][trim($link->textContent)] = $params;
            }
        }
        $this->assertSame(['Standings','Shared board','List'],array_keys($links));
        $this->assertSame(['b.example','This server'],array_keys($links['Shared board']));
        $this->assertSame('week',$links['Standings']['This server']['period'],'Filters survive the trip');
        $this->assertSame('shared',$links['List']['Bots']['view']);

        $this->board->allow(2,self::GAME,true);
        $this->get(['slug'=>'arcade','view'=>'shared']);
        $this->assertStringNotContainsString('stay on this server',$this->renderPage(LauncherController::class,'game'));
    }

    public function testOwnSharedBoardNeedsNoPeerRequest(): void
    {
        $this->send('score.report',$this->report('theirs',['name'=>'River']));
        $this->peerAnswers(null);
        $this->get(['slug'=>'arcade','view'=>'shared','board'=>self::A]);
        $id = $this->board->top(self::BOARD)[0]['id'];
        $this->board->verify($id,"Watched the recording");
        $html = $this->renderPage(LauncherController::class,'game');
        $this->assertStringContainsString('River',$html);
        $this->assertStringContainsString('>Verified</span>',$html,'Only checks made here get the plain badge');
        $this->assertStringNotContainsString('This board belongs to',$html);
        $this->assertSame([],$this->asked);
    }

    public function testAnUnreachablePeerSaysSoAndLeavesLocalScoresAWayBack(): void
    {
        $this->peerAnswers(null);
        $this->get(['slug'=>'arcade','view'=>'shared']);
        $html = $this->renderPage(LauncherController::class,'game');
        $this->assertStringContainsString('b.example is out of reach',$html);
        $this->assertStringNotContainsString('No scores yet',$html);
        $this->assertStringContainsString('>This server</a>',$html);
    }

    public function testAGameWithoutASharedMappingHasNoSharedView(): void
    {
        $this->container['lanpartyDirectory']->map(self::B,'arcade','',[]);
        $this->get(['slug'=>'arcade','view'=>'shared']);
        $html = $this->renderPage(LauncherController::class,'game');
        $this->assertStringNotContainsString('aria-label="Standings"',$html);
        $this->assertStringContainsString('No scores yet',$html);
    }

    public function testScoresUseTheManifestsReadableUnit(): void
    {
        $this->game['scoring']['display'] = ['decimals'=>1,'unit'=>'WPM'];
        $this->container['lanpartyScores']->record('arcade',2,611,['run_ref'=>'readable']);
        $this->get(['slug'=>'arcade']);
        $this->assertStringContainsString('<td data-col="score">61.1 WPM</td>',$this->renderPage(LauncherController::class,'game'));
        $this->get([]);
        $this->assertStringContainsString('<td data-col="score">61.1 WPM</td>',$this->renderPage(ScoresController::class));
        $this->board->allow(2,self::GAME,true);
        $this->container['lanpartyScores']->record('arcade',2,620,['run_ref'=>'shared-readable']);
        $this->get(['shared'=>'1']);
        $this->assertStringContainsString('62.0 WPM',$this->renderPage(ScoresController::class));
    }

    public function testOnlyAdminsCanChangeVerifierPolicyCheckOrDelistRuns(): void
    {
        $reply = $this->send('score.report',$this->report('manual'));
        $fields = ['origin'=>self::B,'game_id'=>self::GAME,'ruleset'=>'1','enabled'=>'1'];
        $this->post(['command'=>'score.verifier']+$fields);
        try {
            $this->renderPage(LanPartyPeersController::class,'update');
            $this->fail('Player must not approve an issuer');
        } catch (AccessForbiddenException) {
            $this->assertNull($this->board->approval(self::B,self::GAME,'1'));
        }
        $c = $this->container;
        $c['userSession']->initialize($c['userModel']->getById(1));
        $this->get([]);
        $html = $this->renderPage(LanPartyPeersController::class);
        $this->assertStringContainsString('Approve verifier for this game and ruleset',$html);
        $this->assertStringContainsString('Delist run',$html);
        $submit = function ($command,$input) use ($c) {
            $this->post(['command'=>$command,'csrf_token'=>$c['token']->getCSRFToken()]+$input);
            return $this->renderPage(LanPartyPeersController::class,'update');
        };
        $this->assertStringContainsString('Revoke verifier',$submit('score.verifier',$fields));
        $this->assertNotNull($this->board->approval(self::B,self::GAME,'1'));
        $submit('score.verifier',['enabled'=>'0']+$fields);
        $this->assertNull($this->board->approval(self::B,self::GAME,'1'));
        $submit('score.verify',['run_id'=>$reply['id'],'evidence_ref'=>'manual-check-42']);
        $this->assertTrue($this->board->top(self::BOARD)[0]['verified']);
        $submit('score.delist',['run_id'=>$reply['id']]);
        $this->assertSame([],$this->board->top(self::BOARD));
    }

    public function testRemovingScoreProtocolCancelsPendingReportsAndVerifierAuthority(): void
    {
        $this->board->allow(2,self::GAME,true);
        $this->board->setVerifier(self::B,self::GAME,'1',true);
        $c = $this->container;
        $c['lanpartyScores']->record('arcade',2,900,['run_ref'=>'pending']);
        $c['userSession']->initialize($c['userModel']->getById(1));
        $this->post(['command'=>'map','origin'=>self::B,'slug'=>'arcade','game_id'=>self::GAME,
            'protocols'=>'save/1','csrf_token'=>$c['token']->getCSRFToken()]);
        $this->renderPage(LanPartyPeersController::class,'update');
        $c['lanpartyScores']->record('arcade',2,901,['run_ref'=>'after']);
        $this->assertSame(0,(int) $c['lanpartyPeers']->query("SELECT COUNT(*) FROM lanparty_outbox
            WHERE operation='score.report'")->fetchColumn());
        $this->assertNull($this->board->approval(self::B,self::GAME,'1'));
        $this->assertSame(901,$c['lanpartyScores']->best('arcade',2));
    }

    public function testLocalSeasonResetCannotRepublishAConflictingRunReference(): void
    {
        $this->board->allow(2,self::GAME,true);
        $scores = $this->container['lanpartyScores'];
        $scores->record('arcade',2,900,['run_ref'=>'one']);
        $scores->resetSeason('arcade');
        $scores->record('arcade',2,901,['run_ref'=>'one']);
        $this->assertSame([900],array_column($this->board->top(self::BOARD),'score'));
        $this->assertSame(1,(int) $this->container['lanpartyPeers']->query("SELECT COUNT(*) FROM lanparty_outbox
            WHERE operation='score.report'")->fetchColumn());
    }
}
