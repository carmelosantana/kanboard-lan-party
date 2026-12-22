<?php
require_once 'tests/units/Base.php';

use Kanboard\Plugin\LanParty\Model\PeerReads;
use KanboardTests\units\Base;

final class PeerReadsTest extends Base
{
    private const PEER = 'https://b.example';
    private string $dir;
    private int $now = 1000;
    private int $asked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/peer-reads-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*'));
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function read(?array $answer, array $question = ['list' => 'humans'], string $peer = self::PEER): ?array
    {
        return (new PeerReads($this->dir, fn () => $this->now))->read($peer, $question, function () use ($answer) {
            $this->asked++;
            return $answer;
        });
    }

    public function testManyReadersShareOneAnswer(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertSame([['name' => 'Cyd']], $this->read([['name' => 'Cyd']]));
        }
        $this->assertSame(1, $this->asked);
        $this->assertSame([['name' => 'Dee']], $this->read([['name' => 'Dee']], ['list' => 'bots']), 'Another board is another question');
        $this->now += PeerReads::FRESH;
        $this->assertSame([], $this->read([]));
        $this->assertSame(3, $this->asked);
    }

    public function testASilentPeerIsLeftAloneForEveryBoard(): void
    {
        $this->assertNull($this->read(null));
        $this->assertNull($this->read([], ['list' => 'bots']));
        $this->assertSame(1, $this->asked);
        $this->assertSame([], $this->read([], peer: 'https://c.example'), 'Other peers are still asked');
        $this->now += PeerReads::REST;
        $this->assertSame([], $this->read([]));
    }

    public function testOnlyOneRequestAtATimeReachesAPeer(): void
    {
        $this->read([['name' => 'Cyd']]);
        $this->now += PeerReads::FRESH;
        $during = [];
        $rows = (new PeerReads($this->dir, fn () => $this->now))->read(self::PEER, ['list' => 'humans'], function () use (&$during) {
            $during = [$this->read([]), $this->read([], ['list' => 'bots'])];
            return [['name' => 'Dee']];
        });
        $this->assertSame([[['name' => 'Cyd']], null], $during, 'Others see the last answer, or none, without waiting');
        $this->assertSame([['name' => 'Dee']], $rows);
        $this->assertSame(1, $this->asked);
    }

    public function testOldAnswersAreRemoved(): void
    {
        $this->read([['name' => 'Cyd']]);
        $this->read([], ['list' => 'bots']);
        $this->now += PeerReads::KEEP + 1;
        $this->read([], ['list' => 'bots']);
        $this->assertCount(1, glob($this->dir.'/*.json'));
    }

    public function testWithoutAWritableFolderThePeerIsNotAsked(): void
    {
        file_put_contents($this->dir, 'in the way');
        $this->assertNull(@$this->read([]));
        $this->assertSame(0, $this->asked);
        unlink($this->dir);
    }
}
