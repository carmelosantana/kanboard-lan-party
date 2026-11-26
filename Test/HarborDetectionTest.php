<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/HarborFixture.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanParty\Plugin;

// kit() means any Harbor is loaded; harbor() means Harbor >= Plugin::HARBOR_MIN is loaded.
class HarborDetectionTest extends Base
{
    use LanPartyHarborFixture;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->releaseContainer();
    }

    private function assertDetects(bool $kit, bool $harbor): void
    {
        $this->assertSame($kit, $this->container['helper']->lanpartyKit->kit(), 'kit()');
        $this->assertSame($harbor, $this->container['helper']->lanpartyKit->harbor(), 'harbor()');
    }

    public function testNoPluginLoaderMeansNoHarbor(): void
    {
        unset($this->container['pluginLoader']);
        $this->assertDetects(false, false);
    }

    // Kills: detecting Harbor with class_exists(); every plugin is autoloadable in the runner.
    public function testALoaderWithoutHarborMeansNoHarbor(): void
    {
        $this->withoutHarbor();
        $this->assertDetects(false, false);
    }

    // Kills: harbor() without the version_compare.
    public function testHarbor20DelegatesButIsNotCurrent(): void
    {
        $this->withHarbor20();
        $this->assertDetects(true, false);
    }

    public function testHarbor21IsCurrent(): void
    {
        $this->withHarbor();
        $this->assertDetects(true, true);
    }
}
