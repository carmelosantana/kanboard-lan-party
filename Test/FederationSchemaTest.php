<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/FederationHarness.php';

use Kanboard\Plugin\LanParty\Schema;
use Kanboard\Plugin\LanParty\Model\PeerStore;
use KanboardTests\units\Base;

class FederationSchemaTest extends Base
{
    use FederationHarness;

    public function testUpgradeKeepsLocalDataAndIsReplayable(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db']->getConnection();
        Schema\version_1($db);
        Schema\version_2($db);
        Schema\version_3($db);
        $db->exec("INSERT INTO lanparty_scores (game_slug,user_id,score,created_at) VALUES ('pop',1,90,1)");
        $db->exec("INSERT INTO lanparty_saves (game_slug,user_id,data,updated_at) VALUES ('pop',1,'{}',1)");
        $db->exec("INSERT INTO lanparty_runs (game_slug,user_id,token_hash,issued_at) VALUES ('pop',1,'abc',1)");
        $this->assertSame(9, Schema\VERSION);
        Schema\version_4($db);
        $store = new PeerStore($db);
        $store->enroll('https://b.example', 'g1');
        Schema\version_4($db);
        Schema\version_5($db);
        $db->exec("INSERT INTO lanparty_home_players (user_id,player_id) VALUES (1,'stable')");
        Schema\version_5($db);
        $this->assertSame('stable', trim($db->query('SELECT player_id FROM lanparty_home_players')->fetchColumn()));
        foreach (['links', 'grants'] as $table) {
            $this->assertSame(0, (int) $db->query("SELECT count(*) FROM lanparty_$table")->fetchColumn());
        }
        $this->assertSame('g1', $store->peer('https://b.example')['generation']);
        Schema\version_6($db);
        $db->exec("INSERT INTO lanparty_save_versions (user_id,game_slug,revision) VALUES (1,'pop','rev')");
        Schema\version_6($db);
        $this->assertSame('rev', trim($db->query('SELECT revision FROM lanparty_save_versions')->fetchColumn()));
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM lanparty_save_cursors')->fetchColumn());
        foreach ([7=>'shared_results',8=>'friends',9=>'rooms'] as $version=>$table) {
            $migration = 'Kanboard\\Plugin\\LanParty\\Schema\\version_'.$version;
            $migration($db);
            $migration($db);
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM lanparty_$table")->fetchColumn());
            $this->assertSame('stable', trim($db->query('SELECT player_id FROM lanparty_home_players')->fetchColumn()));
        }
        foreach (['scores' => 'score', 'saves' => 'data', 'runs' => 'token_hash'] as $table => $field) {
            $this->assertSame(['scores'=>'90','saves'=>'{}','runs'=>'abc'][$table],
                trim((string) $db->query("SELECT $field FROM lanparty_$table")->fetchColumn()));
        }
    }

    public function testStoresAreIndependentAndReceiptIsUniqueAcrossConnections(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('File-backed two-connection SQLite fixture');
        }
        $path = tempnam(sys_get_temp_dir(), 'lp-test');
        try {
            $a = $this->peerDatabase('sqlite:'.$path);
            $b = $this->peerDatabase();
            $other = new PDO('sqlite:'.$path);
            $store = new PeerStore($a);
            $store->enroll('https://b.example', 'g1');
            $this->assertNull((new PeerStore($b))->peer('https://b.example'));
            $sql = "INSERT INTO lanparty_receipts (peer,generation,operation_id,request_hash,result_json) VALUES ('b','g1','op','hash','{}')";
            $a->beginTransaction();
            $a->exec($sql);
            $a->rollBack();
            $other->exec($sql);
            $this->expectException(PDOException::class);
            $a->exec($sql);
        } finally {
            unlink($path);
        }
    }
}
