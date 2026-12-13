<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\ManifestValidator;
use Kanboard\Plugin\LanParty\Plugin;

// Rackrise, the server-rack idle builder: it must pass every rule the registry and the game contract set.
class RackriseGameTest extends Base
{
    private const DIR = __DIR__.'/../Games/rackrise';
    private const SCRIPTS = ['rackrise-catalog.js', 'rackrise-sprites.js', 'rackrise-core.js', 'rackrise-view.js', 'rackrise-sound.js', 'rackrise.js'];
    private const BINARY = '/\.(webp|jpg|mp3)$/';

    private function manifest(): array
    {
        $manifest = json_decode((string) file_get_contents(self::DIR.'/game.json'), true);
        $this->assertIsArray($manifest, 'rackrise/game.json is not valid JSON');
        return $manifest;
    }

    /** Every file in the game folder, relative to it. */
    private function files(): array
    {
        $out = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::DIR, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $out[] = substr($file->getPathname(), strlen(self::DIR) + 1);
        }
        sort($out);
        return $out;
    }

    public function testManifestValidatesWithTheAgreedValues(): void
    {
        $manifest = $this->manifest();
        $this->assertSame([], (new ManifestValidator())->validate($manifest));

        $this->assertSame('rackrise', $manifest['slug']);
        $this->assertSame('Rackrise', $manifest['title']);
        $this->assertSame('original', $manifest['kind']);
        $this->assertSame('MIT', $manifest['licence']);
        $this->assertSame('CC-BY-4.0', $manifest['content_licence']);
        $this->assertSame('index.html', $manifest['entry']);
        $this->assertSame(['min' => 1, 'max' => 1], $manifest['players']);
        $this->assertSame(['solo', 'async'], $manifest['modes']);
        $this->assertSame([], $manifest['files']);
        $this->assertSame(['cover' => 'cover.jpg', 'hero' => 'hero.jpg'], $manifest['art']);

        $scoring = $manifest['scoring'];
        // Kills: a lower-is-better table, a cap under the core's, or a table the three budgets share.
        $this->assertSame('high', $scoring['order']);
        $this->assertSame('$/day', $scoring['unit']);
        $this->assertSame(50000000, $scoring['max']);
        $this->assertSame(60, $scoring['min_seconds']);
        $this->assertSame('1', $scoring['ruleset']);
        $this->assertSame(['seed', 'shoestring', 'backed'], array_column($scoring['modes'], 'id'));
    }

    public function testTheScoreCapAndBudgetsMatchTheCatalog(): void
    {
        $catalog = (string) file_get_contents(self::DIR.'/rackrise-catalog.js');
        // Kills: the manifest and the rules disagreeing on the cap, so a legal score is refused by the server.
        $this->assertMatchesRegularExpression('/scoreMax:\s*'.$this->manifest()['scoring']['max'].'\b/', $catalog);
        foreach (array_column($this->manifest()['scoring']['modes'], 'id') as $budget) {
            $this->assertMatchesRegularExpression('/\b'.$budget.':\s*\{/', $catalog, $budget.' is not a budget in the catalog');
        }
    }

    public function testThePluginListsRackriseWithoutErrors(): void
    {
        $this->container['lanpartyGames'] = [];
        (new Plugin($this->container))->initialize();

        $game = $this->container['gameRegistry']->get('rackrise');
        $this->assertNotNull($game, 'rackrise is not listed by the registry');
        $this->assertSame('LanParty', $game['plugin']);
        $this->assertSame('plugins/LanParty/Games/rackrise/', $game['base_url']);
    }

    public function testArtIsTheAgreedShape(): void
    {
        foreach (['cover.jpg' => 2 / 3, 'hero.jpg' => 21 / 9] as $file => $ratio) {
            $size = getimagesize(self::DIR.'/'.$file);
            $this->assertNotFalse($size, $file);
            $this->assertSame(IMAGETYPE_JPEG, $size[2], $file);
            $this->assertEqualsWithDelta($ratio, $size[0] / $size[1], 0.001, $file.' aspect ratio');
            $this->assertLessThanOrEqual(300 * 1024, filesize(self::DIR.'/'.$file), $file);
        }
    }

    public function testEveryFileFollowsThePathRules(): void
    {
        $files = $this->files();
        foreach (array_merge(self::SCRIPTS, ['index.html', 'rackrise.css', 'cover.jpg', 'hero.jpg', 'README.md', 'parts/rack.webp', 'sounds/hum.mp3']) as $needed) {
            $this->assertContains($needed, $files);
        }
        foreach ($files as $relative) {
            $this->assertTrue(ManifestValidator::isSafeRelativePath($relative), $relative);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.\/-]+$/', $relative);
            $this->assertDoesNotMatchRegularExpression(GameRegistry::BANNED_FILE, $relative);
            $this->assertFalse(is_link(self::DIR.'/'.$relative), $relative);
            foreach (explode('/', 'rackrise/'.$relative) as $segment) {
                $this->assertStringStartsNotWith('data', strtolower($segment), $relative);
                $this->assertStringStartsNotWith('.', $segment, $relative);
            }
        }
    }

    public function testIndexLoadsTheSdkFirstAndHasNoInlineScript(): void
    {
        $html = (string) file_get_contents(self::DIR.'/index.html');
        preg_match('#<script\b[^>]*>#i', $html, $first);
        $this->assertSame('<script src="../../../LanParty/Assets/js/lanparty-sdk.js?v=0.4.0">', $first[0] ?? null);

        preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $scripts, PREG_SET_ORDER);
        $this->assertCount(1 + count(self::SCRIPTS), $scripts);
        foreach ($scripts as [$tag, $attrs, $body]) {
            $this->assertMatchesRegularExpression('/\bsrc="[^"]+"/', $attrs, $tag);
            $this->assertSame('', trim($body), $tag);
        }
        $this->assertDoesNotMatchRegularExpression('/<[^>]*\son[a-z]+\s*=/i', $html, 'no on*= attributes');
        $this->assertStringNotContainsString(' style=', $html, 'styles live in rackrise.css');
    }

    public function testVersionsItsOwnScriptsAndStylesInLoadOrder(): void
    {
        $html = (string) file_get_contents(self::DIR.'/index.html');
        $v = '?v='.$this->manifest()['version'];
        $this->assertStringContainsString('<link rel="stylesheet" href="rackrise.css'.$v.'">', $html);
        $at = 0;
        foreach (self::SCRIPTS as $script) {
            // Kills: the page glue loading before the rules, or a script left on an old version after a bump.
            $next = strpos($html, '<script src="'.$script.$v.'"></script>', $at);
            $this->assertNotFalse($next, $script.' is missing, unversioned or out of order');
            $at = $next;
        }
    }

    public function testThePageNeverUsesSandboxedDialogs(): void
    {
        // Kills: window.confirm / alert / prompt, which the sandboxed frame silently refuses.
        foreach (self::SCRIPTS as $script) {
            $js = (string) file_get_contents(self::DIR.'/'.$script);
            $this->assertDoesNotMatchRegularExpression('/\b(window\.)?(confirm|alert|prompt)\(/', $js, $script);
        }
    }

    public function testSoundStartsOffAndLightsStartOn(): void
    {
        $html = (string) file_get_contents(self::DIR.'/index.html');
        // Kills: a page that opens with sound playing, or with the room already dark.
        $this->assertStringContainsString('<button type="button" id="sound" class="quiet" aria-pressed="false">Sound off</button>', $html);
        $this->assertStringContainsString('<button type="button" id="lights" class="quiet" aria-pressed="false">Lights off</button>', $html);
        $this->assertStringNotContainsString('<audio', $html);
        $this->assertStringNotContainsString('autoplay', $html);
        $js = (string) file_get_contents(self::DIR.'/rackrise.js');
        $this->assertStringContainsString('var prefs = { lights: true, sound: false };', $js);
    }

    public function testMakesNoExternalRequests(): void
    {
        foreach ($this->files() as $relative) {
            if ($relative === 'README.md' || preg_match(self::BINARY, $relative)) {
                continue; // prose and pictures, never run by the game
            }
            $text = str_replace('http://www.w3.org/2000/svg', '', (string) file_get_contents(self::DIR.'/'.$relative));
            $this->assertDoesNotMatchRegularExpression('#(https?:)?//[a-z0-9.-]+\.[a-z]{2,}#i', $text, $relative);
            $this->assertDoesNotMatchRegularExpression('/\b(fetch|XMLHttpRequest|localStorage|sessionStorage|indexedDB)\b/', $text, $relative);
        }
    }
}
