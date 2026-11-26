<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanParty\Plugin;

// Tag == plugin.json == getPluginVersion(): drift across the three is the most common release defect.
class PluginVersionTest extends Base
{
    public function testVersionsAgree(): void
    {
        $json = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame('0.4.0', $json['version']);
        $this->assertSame($json['version'], (new Plugin($this->container))->getPluginVersion());
        $this->assertSame([], $json['requires']);
        $this->assertSame(['Agents', 'Harbor'], array_column($json['recommends'], 'plugin'));
        $this->assertSame(
            ['plugin' => 'Agents', 'min_version' => '0.5.0', 'reason' => 'keeps agent users off the leaderboards'],
            $json['recommends'][0]
        );
        $this->assertSame(
            ['plugin' => 'Harbor', 'min_version' => '2.1.0', 'reason' => 'draws the game library with the suite\'s design system'],
            $json['recommends'][1]
        );
        $this->assertSame('2.1.0', Plugin::HARBOR_MIN);
        $this->assertSame(Plugin::HARBOR_MIN, $json['recommends'][1]['min_version']);
    }
}
