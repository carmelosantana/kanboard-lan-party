<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';
require_once __DIR__.'/HarborFixture.php';

use KanboardTests\units\Base;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\LanParty\Controller\LauncherController;
use Kanboard\Plugin\LanParty\Model\ScoreModel;
use Kanboard\Plugin\LanParty\Plugin;

// The game page on the kit, in three modes. The Play button is lanparty-host.js's whole input: its data-lp-*
// names, their order and their decoded values are pinned to what main (0.2.0) rendered.
class GamePageTest extends Base
{
    use EndpointHarness;
    use LanPartyHarborFixture;

    /** data-lp-* names in order, captured from main's game.php for a scored game opened from a challenge link. */
    private const MAIN_ATTRIBUTES = ['slug', 'src', 'csrf', 'run', 'endpoints', 'base', 'game', 'player', 'share', 'level', 'seed'];

    /** The decoded values main rendered for that page; csrf and run are masked (fresh per render). */
    private const MAIN_VALUES = [
        'slug' => 'arcade',
        'src' => '/plugins/scored/Games/arcade/index.html',
        'endpoints' => [
            'score' => '/?controller=ScoreController&action=submit&plugin=LanParty',
            'scores' => '/?controller=ScoreController&action=board&slug=arcade&plugin=LanParty',
            'save' => '/?controller=SaveController&action=save&plugin=LanParty',
            'load' => '/?controller=SaveController&action=load&slug=arcade&plugin=LanParty',
        ],
        'base' => '/plugins/scored/Games/arcade/',
        'game' => ['slug' => 'arcade', 'title' => 'Arcade', 'version' => '0.1.0'],
        'player' => ['id' => 2, 'name' => 'Amy', 'avatar_url' => null],
        'share' => '/?controller=LauncherController&action=game&plugin=LanParty&slug=arcade',
        'level' => '3',
        'seed' => 'abc',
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

    private function render(array $get): string
    {
        $this->get($get);
        $html = '';
        $resp = $this->createMock(Response::class);
        $resp->method('html')->willReturnCallback(function ($out) use (&$html) { $html = (string) $out; });
        unset($this->container['response']);
        $this->container['response'] = $resp;
        (new LauncherController($this->container))->game();
        return $html;
    }

    private function challengePage(): string
    {
        (new ScoreModel($this->container))->submit($this->container['gameRegistry']->get('arcade'), 2, 640, '3', null, null);
        return $this->render(['slug' => 'arcade', 'level' => '3', 'seed' => 'abc', 'from' => '2']);
    }

    private function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    /**
     * Kills: reordering, renaming or dropping a data-lp-* attribute (data-lp-run before data-lp-csrf), or changing a
     * decoded value the host reads.
     *
     * @dataProvider modes
     */
    public function testPlayButtonAttributesMatchMain(string $mode): void
    {
        $this->mode($mode);
        $html = $this->challengePage();
        $this->assertSame(1, preg_match('/<button\b[^>]*\blp-play\b[^>]*>/s', $html, $tag));
        preg_match_all('/\sdata-lp-([a-z]+)="([^"]*)"/', $tag[0], $m, PREG_SET_ORDER);
        $this->assertSame(self::MAIN_ATTRIBUTES, array_column($m, 1));
        $values = [];
        foreach ($m as [, $name, $raw]) {
            $values[$name] = html_entity_decode($raw, ENT_QUOTES);
        }
        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/D', $values['csrf']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $values['run']);
        unset($values['csrf'], $values['run']);
        foreach (['endpoints', 'game', 'player'] as $json) {
            $values[$json] = json_decode($values[$json], true);
        }
        $this->assertSame(self::MAIN_VALUES, $values);
    }

    /**
     * Kills: dropping the .lp-launcher wrapper (the host's click delegation and overlay root).
     *
     * @dataProvider modes
     */
    public function testPlaySitsInsideTheLauncherRoot(string $mode): void
    {
        $this->mode($mode);
        $xpath = $this->dom($this->render(['slug' => 'arcade']));
        $play = $xpath->query('//button[contains(concat(" ", normalize-space(@class), " "), " lp-play ")]');
        $this->assertSame(1, $play->length);
        $this->assertSame(1, $xpath->query('ancestor::div[contains(concat(" ", normalize-space(@class), " "), " lp-launcher ")]', $play->item(0))->length);
    }

    /**
     * Kills: a player name echoed raw on the leaderboard or in the challenge callout, the challenge outside an info
     * callout, the body missing its level and seed, an empty board that is not the kit empty state, the Play button
     * without core's button classes, or the old lp- page markup.
     *
     * @dataProvider modes
     */
    public function testGamePageMarkup(string $mode): void
    {
        $this->mode($mode);
        // Before any score, so arcade's board is empty.
        $empty = $this->render(['slug' => 'arcade']);
        $this->assertMatchesRegularExpression('/<section>\s*<h3>Leaderboard<\/h3>.*?<div data-slot="empty">\s*<h3>No scores yet<\/h3>/s', $empty);
        $this->assertStringNotContainsString('data-slot="callout"', $empty);

        $hostile = '<img src=x onerror=alert(1)>';
        $id = (new \Kanboard\Model\UserModel($this->container))->create(['username' => 'evil', 'name' => $hostile]);
        (new ScoreModel($this->container))->submit($this->container['gameRegistry']->get('arcade'), $id, 640, '3', null, null);
        $html = $this->render(['slug' => 'arcade', 'level' => '3', 'seed' => 'abc', 'from' => (string) $id]);
        // First, so attribute order (tabindex before data-kind) cannot slip past it.
        $this->assertSame(1, substr_count($html, 'data-kind="hero"'));
        $this->assertSame(0, $this->heroesWithTabindex($html), 'a hero is not focusable');

        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+\s*=/i', $html);
        $escaped = '&lt;img src=x onerror=alert(1)&gt;';
        $this->assertMatchesRegularExpression('/<td data-col="name">'.preg_quote($escaped, '/').' <span data-slot="pill" data-tone="neutral">Unverified<\/span>\s*<\/td>\s*<td data-col="score">640<\/td>/', $html);
        $this->assertMatchesRegularExpression('/<td data-col="rank">1<\/td>/', $html);
        $this->assertMatchesRegularExpression('/data-slot="callout" data-tone="info"[^>]*>\s*<strong>Beat '.preg_quote($escaped, '/').'’s best: 640<\/strong>\s*<span>Level 3 · Seed abc<\/span>/', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);

        $this->assertMatchesRegularExpression('/<div data-slot="stage" data-kind="hero">\s*<img data-slot="media-hero-art" src="\/plugins\/scored\/Games\/arcade\/cover.svg" alt="">\s*<div data-slot="media-hero-body">/', $html);
        $this->assertMatchesRegularExpression('/data-slot="media-hero-body">.*?<h2>Arcade<\/h2>.*?<button type="button" class="btn btn-blue lp-play"/s', $html);
        $this->assertMatchesRegularExpression('/<p><small>Code licence: MIT · Content licence: CC-BY-4.0<\/small><\/p>/', $html);
        $this->assertMatchesRegularExpression('/<section>\s*<h3>Leaderboard<\/h3>\s*<form method="get"/', $html);
        $filters = $this->dom($html)->query('//div[@data-slot="toolbar"]/div[@data-slot="toolbar-filters"]/nav[@data-slot="segmented"]/a[@aria-current="page"]');
        $this->assertSame(3, $filters->length);
        $this->assertDoesNotMatchRegularExpression('/class="lp-(?!launcher|play)/', $html);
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
