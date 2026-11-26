<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/HarborFixture.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanParty\Plugin;

// lanpartyKit delegates empty, callout and pill to Harbor's kit when any Harbor is loaded, else renders its own
// core-styled partials with the same data-slot, data-tone and role. Helpers take raw strings and escape once.
class LanPartyKitHelperTest extends Base
{
    use LanPartyHarborFixture;

    private const HOSTILE = '<img src=x onerror=alert(1)>';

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

    private function kit()
    {
        return $this->container['helper']->lanpartyKit;
    }

    /**
     * Kills: a fallback callout that echoes the title or body raw, double-escapes t()/e() output, or drops the core
     * alert classes; and a bridge that keeps core's alert classes under Harbor (kit.css would style it twice).
     *
     * @dataProvider modes
     */
    public function testCallout(string $mode): void
    {
        $this->mode($mode);
        $html = $this->kit()->callout(e('Beat %s’s best: %s', '<b>Amy</b>', 640), e('Level %s · Seed %s', '3', 'x'), 'info');
        $this->assertStringContainsString('data-slot="callout"', $html);
        $this->assertStringContainsString('data-tone="info"', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('Beat &lt;b&gt;Amy&lt;/b&gt;’s best: 640', $html);
        $this->assertStringContainsString('Level 3 · Seed x', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
        $this->assertStringNotContainsString('<b>', $html);

        $error = $this->kit()->callout(self::HOSTILE, self::HOSTILE, 'error');
        $this->assertStringContainsString('role="alert"', $error);
        $this->assertStringNotContainsString('<img', $error);
        $warning = $this->kit()->callout('Careful', '', 'warning');
        if ($mode === 'core') {
            $this->assertMatchesRegularExpression('/class="alert alert-info"/', $html);
            $this->assertMatchesRegularExpression('/class="alert alert-error"/', $error);
            $this->assertMatchesRegularExpression('/class="alert"/', $warning);
        } else {
            foreach ([$html, $error, $warning] as $out) {
                $this->assertStringNotContainsString('alert-', $out);
                $this->assertDoesNotMatchRegularExpression('/class="alert/', $out);
            }
        }
    }

    /**
     * Kills: Template/fallback/pill.php echoing the label raw.
     *
     * @dataProvider modes
     */
    public function testPill(string $mode): void
    {
        $this->mode($mode);
        $this->assertSame('<span data-slot="pill" data-tone="neutral">1–4P</span>', trim($this->kit()->pill('1–4P')));
        $hostile = $this->kit()->pill(self::HOSTILE);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $hostile);
        $this->assertStringNotContainsString('<img', $hostile);
    }

    /**
     * Kills: an empty state that echoes its title raw, or escapes a trusted action closure.
     *
     * @dataProvider modes
     */
    public function testEmpty(string $mode): void
    {
        $this->mode($mode);
        $html = $this->kit()->empty('No scores yet', '');
        $this->assertStringContainsString('data-slot="empty"', $html);
        $this->assertStringContainsString('No scores yet', $html);
        $this->assertStringNotContainsString('data-slot="empty-action"', $html);

        $html = $this->kit()->empty(self::HOSTILE, self::HOSTILE, fn () => '<a href="/x">Back</a>');
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('<a href="/x">Back</a>', $html);
        $this->assertStringContainsString('data-slot="empty-action"', $html);
        $this->assertStringContainsString('&lt;a href=&quot;/y&quot;&gt;', $this->kit()->empty('t', '', '<a href="/y">'));
    }

    // Kills: a fallback partial with inline script, inline style or an on*= handler (Kanboard's CSP blocks them).
    public function testFallbackPartialsHaveNoInlineCode(): void
    {
        $files = glob(__DIR__.'/../Template/fallback/*.php');
        $this->assertSame(['callout.php', 'empty.php', 'pill.php'], array_map('basename', $files));
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('#<script|\sstyle\s*=|\son[a-z]+\s*=#i', file_get_contents($file), basename($file));
        }
    }
}
