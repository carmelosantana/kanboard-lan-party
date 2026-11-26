<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';
require_once __DIR__.'/HarborFixture.php';

use KanboardTests\units\Base;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\LanParty\Controller\LauncherController;
use Kanboard\Plugin\LanParty\Plugin;

// The launcher writes Harbor 2.1.0's media markup contract itself; the contract list is frozen here as in Harbor.
class MediaContractTest extends Base
{
    use EndpointHarness;
    use LanPartyHarborFixture;

    private const CONTRACT = [
        'media-grid', 'media-card', 'media-card-link', 'media-card-art', 'media-card-title', 'media-card-meta',
        'media-card-action', 'media-hero-art', 'media-hero-body', 'pager',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        $this->setUpEndpoints();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->releaseContainer();
    }

    private function render(string $action, array $get = []): string
    {
        $this->get($get);
        $html = '';
        $resp = $this->createMock(Response::class);
        $resp->method('html')->willReturnCallback(function ($out) use (&$html) { $html = (string) $out; });
        unset($this->container['response']);
        $this->container['response'] = $resp;
        (new LauncherController($this->container))->$action();
        return $html;
    }

    private function launcher(string $html): string
    {
        $start = strpos($html, '<div class="lp-launcher');
        $this->assertNotFalse($start, 'the .lp-launcher root');
        return substr($html, $start);
    }

    private function hostileGame(): array
    {
        $game = $this->container['gameRegistry']->get('arcade');
        $game['title'] = 'Rip & tear <b>politely</b>';
        return $game;
    }

    /**
     * Kills: a template that writes a slot outside the frozen contract, or drops one Harbor's media module styles.
     *
     * @dataProvider modes
     */
    public function testLauncherUsesOnlyContractSlots(string $mode): void
    {
        $this->mode($mode);
        (new \Kanboard\Plugin\LanParty\Model\ScoreModel($this->container))->submit($this->container['gameRegistry']->get('arcade'), 2, 640, null, null, null);
        $html = $this->launcher($this->render('index'));
        preg_match_all('/data-slot="((?:media-|pager)[^"]*)"/', $html, $m);
        $this->assertSame([], array_values(array_diff(array_unique($m[1]), self::CONTRACT)));
        foreach (['media-grid', 'media-card', 'media-card-link', 'media-card-art', 'media-card-title', 'media-card-meta', 'media-hero-art', 'media-hero-body'] as $slot) {
            $this->assertContains($slot, $m[1], $slot);
        }
        preg_match_all('/data-layout="([^"]*)"/', $html, $layouts);
        $this->assertSame(['strip'], array_values(array_unique($layouts[1])));
        preg_match_all('/data-ratio="([^"]*)"/', $html, $ratios);
        $this->assertSame(['poster'], array_values(array_unique($ratios[1])));
        // A card's link holds only the art and the title; its pill and meta sit beside it.
        $this->assertDoesNotMatchRegularExpression('/data-slot="media-card-link"(?:(?!<\/a>).)*data-slot="(?:pill|media-card-meta)"/s', $html);
    }

    /**
     * Kills: dropping url->dir() from the cover path, a strip per game instead of per row, a focusable hero, the
     * hero Play losing core's button classes, or an inline script or handler.
     *
     * @dataProvider modes
     */
    public function testLauncherMarkup(string $mode): void
    {
        $this->mode($mode);
        $html = $this->render('index');
        // First, so attribute order (tabindex before data-kind) cannot slip past it.
        $this->assertSame(1, substr_count($html, 'data-kind="hero"'));
        $this->assertSame(0, $this->heroesWithTabindex($html), 'a hero is not focusable');
        $this->assertStringContainsString('src="/plugins/scored/Games/arcade/cover.svg"', $html);
        $this->assertMatchesRegularExpression('/<li data-slot="media-card" data-ratio="poster">\s*<a data-slot="media-card-link" href="\/\?controller=LauncherController&amp;action=game&amp;plugin=LanParty&amp;slug=arcade">\s*<span data-slot="media-card-art"><img src="\/plugins\/scored\/Games\/arcade\/cover.svg" alt="" loading="lazy" decoding="async"><\/span>/', $html);
        $this->assertSame(1, substr_count($html, 'data-layout="strip"'));
        $this->assertMatchesRegularExpression('/<section>\s*<h2>LAN Party Originals<\/h2>\s*<ul data-slot="media-grid" data-layout="strip" aria-label="LAN Party Originals">/', $html);
        $this->assertMatchesRegularExpression('/<div data-slot="stage" data-kind="hero">/', $html);
        $this->assertMatchesRegularExpression('/data-slot="media-hero-body">.*?<a class="btn btn-blue" href="\/\?controller=LauncherController&amp;action=game&amp;plugin=LanParty&amp;slug=[a-z]+">Play<\/a>/s', $html);
        $this->assertStringNotContainsString('lp-hero', $html);
        $this->assertStringNotContainsString('lp-card', $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+\s*=/i', $html);

        // One strip per row label.
        $this->withEngineGame();
        $this->assertSame(2, substr_count($this->render('index'), 'data-layout="strip"'));
    }

    /**
     * Kills: a card or hero title echoed raw (or escaped twice).
     *
     * @dataProvider modes
     */
    public function testTitlesAreEscapedOnce(string $mode): void
    {
        $this->mode($mode);
        $game = $this->hostileGame();
        $template = $this->container['template'];
        foreach ([
            'card' => $template->render('LanParty:launcher/card', ['game' => $game, 'best' => 3]),
            'hero' => $template->render('LanParty:launcher/index', ['hero' => $game, 'rows' => ['Row' => [$game]], 'bests' => []]),
        ] as $where => $out) {
            $this->assertStringContainsString('Rip &amp; tear &lt;b&gt;politely&lt;/b&gt;', $out, $where);
            $this->assertStringNotContainsString('<b>', $out, $where);
            $this->assertStringNotContainsString('&amp;amp;', $out, $where);
        }
    }

    private function withEngineGame(): void
    {
        $this->container['lanpartyGames'] = array_merge($this->container['lanpartyGames'], [['plugin' => 'engines', 'path' => __DIR__.'/fixtures/games/engines/Games/doomish']]);
        unset($this->container['gameRegistry']);
        $this->container['gameRegistry'] = fn ($c) => new \Kanboard\Plugin\LanParty\Model\GameRegistry($c, __DIR__.'/fixtures/games');
    }

    private function heroesWithTabindex(string $html): int
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        return (new DOMXPath($doc))->query('//*[@data-kind="hero"][@tabindex]')->length;
    }
}
