<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';
require_once __DIR__.'/HarborFixture.php';

use KanboardTests\units\Base;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\LanParty\Controller\ModerationController;
use Kanboard\Plugin\LanParty\Controller\SaveController;
use Kanboard\Plugin\LanParty\Controller\ScoreController;
use Kanboard\Plugin\LanParty\Plugin;
use Symfony\Contracts\EventDispatcher\Event;

// Which stylesheets and kit modules LanParty asks for, per route and per render mode, and the two stylesheets' budget.
class LanPartyAssetsTest extends Base
{
    use EndpointHarness;
    use LanPartyHarborFixture;

    private const CSS = __DIR__.'/../Assets/css/lanparty.css';
    private const FALLBACK = __DIR__.'/../Assets/css/lanparty-fallback.css';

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

    private function css(): string
    {
        return $this->container['helper']->hook->asset('css', 'template:layout:css');
    }

    private function route(string $controller, string $action, ?string $plugin = 'LanParty'): void
    {
        unset($this->container['request']);
        $this->container['request'] = new \Kanboard\Core\Http\Request(
            $this->container, ['REQUEST_METHOD' => 'GET'], ['controller' => $controller, 'action' => $action, 'plugin' => $plugin ?? ''], [], [], []
        );
        $this->container['router']->dispatch();
    }

    private function modulesWithoutHarborPhone(string $controller, string $action, ?string $plugin = 'LanParty'): array
    {
        $this->route($controller, $action, $plugin);
        $requested = [];
        $router = $this->container['router'];
        $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin() ?: null]);
        // Harbor loads its phone and shell modules on every signed-in page.
        return array_values(array_diff($requested, ['phone', 'shell']));
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }

    /**
     * Kills: hooking lanparty.css or the fallback from Plugin::initialize() or from a non-launcher controller.
     *
     * @dataProvider modes
     */
    public function testModerationAndEndpointsLinkNoLanPartyCss(string $mode): void
    {
        $this->mode($mode);
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $html = '';
        $resp = $this->createMock(Response::class);
        $resp->method('html')->willReturnCallback(function ($out) use (&$html) { $html = (string) $out; });
        unset($this->container['response']);
        $this->container['response'] = $resp;
        (new ModerationController($this->container))->index();
        $this->assertStringContainsString('</html>', $html);
        $this->assertStringNotContainsString('LanParty/Assets/css', $html);

        $this->get(['slug' => 'arcade']);
        (new ScoreController($this->container))->board();
        (new SaveController($this->container))->load();
        $this->assertStringNotContainsString('LanParty/Assets/css', $this->css());
    }

    /** @return array<string, array{string, list<string>}> */
    public static function kitModes(): array
    {
        return ['harbor' => ['harbor', ['media']], 'harbor20' => ['harbor20', ['float']]];
    }

    /**
     * Kills: a listener that ignores the controller or the action, and asking Harbor 2.0 for `media`.
     *
     * @dataProvider kitModes
     */
    public function testKitModulesOnlyForLauncherPages(string $mode, array $expected): void
    {
        $this->mode($mode);
        foreach (['index', 'game', 'GAME', 'Index'] as $action) {
            $this->assertSame($expected, $this->modulesWithoutHarborPhone('LauncherController', $action), $action);
        }
        $this->assertSame([], $this->modulesWithoutHarborPhone('LauncherController', 'other'));
        foreach ([['ScoreController', 'submit'], ['ScoreController', 'board'], ['SaveController', 'save'],
                  ['SaveController', 'load'], ['ModerationController', 'remove']] as [$c, $a]) {
            $this->assertSame([], $this->modulesWithoutHarborPhone($c, $a), "$c::$a");
        }
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        $this->mode('harbor');
        foreach (['index', 'confirmRemove'] as $action) {
            $this->assertSame(['settings'], $this->modulesWithoutHarborPhone('ModerationController', $action));
        }
        foreach (['remove', 'saveEvent', 'endEvent'] as $action) {
            $this->assertSame([], $this->modulesWithoutHarborPhone('ModerationController', $action));
        }
        $this->assertSame([], $this->modulesWithoutHarborPhone('DashboardController', 'show', null));
        $this->assertSame([], $this->modulesWithoutHarborPhone('ModerationController', 'index', 'OtherPlugin'));
    }

    /**
     * Kills: asking Harbor 2.0 for a module it does not know (it logs a warning), and a module registered twice.
     *
     * @dataProvider kitModes
     */
    public function testBootstrapRegistersTheKitModulesOnce(string $mode, array $expected): void
    {
        $this->mode($mode);
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        // The harbor20 double runs Harbor 2.1's ModuleLoader, which knows `media`, so this never-warning check cannot
        // fail in harbor20; there the merge equality in testKitModulesOnlyForLauncherPages (['float'], never 'media')
        // and the kit-media.css count below are what keep Harbor 2.0 from being asked for `media`.
        $logger->expects($this->never())->method('warning');
        $this->container['logger'] = $logger;
        $this->assertSame($expected, $this->modulesWithoutHarborPhone('LauncherController', 'game'));
        $this->container['dispatcher']->dispatch(new Event(), 'app.bootstrap');
        $css = $this->css();
        $this->assertSame(1, substr_count($css, 'plugins/Harbor/Assets/css/kit-float.css'));
        $this->assertSame($mode === 'harbor' ? 1 : 0, substr_count($css, 'plugins/Harbor/Assets/css/kit-media.css'));
    }

    // Kills: the old launcher theme left in lanparty.css, the overlay losing its full-viewport geometry, or a dark
    // title on the black overlay without Harbor.
    public function testLanPartyCssHoldsOnlyTheOverlayGeometry(): void
    {
        $css = self::stripComments(file_get_contents(self::CSS));
        $this->assertLessThanOrEqual(1024, strlen($css));
        preg_match_all('~([^{}]+)\{~', $css, $m);
        foreach ($m[1] as $selector) {
            foreach (explode(',', $selector) as $one) {
                $this->assertMatchesRegularExpression('~\A\s*\.lp-overlay(?:-bar|-frame)?(?![-\w])[^\s,]*\s*\z~', $one, 'selector: '.trim($one));
            }
        }
        $overlay = $this->rule($css, '.lp-overlay');
        // Without Harbor no --foreground is set, so the bar's title needs its own light colour on the black overlay.
        foreach (['position: fixed', 'inset: 0', 'padding: 0', 'border-radius: 0', 'background: var(--background, #000)',
                  'color: var(--foreground, #fff)', 'color-scheme: dark'] as $decl) {
            $this->assertStringContainsString($decl, $overlay);
        }
    }

    // Kills: a fallback that lets the 2100x900 hero or the covers overflow a phone, or that restyles kit components.
    public function testFallbackCapsArtAndLeavesComponentsToCore(): void
    {
        $css = self::stripComments(file_get_contents(self::FALLBACK));
        $this->assertLessThanOrEqual(1536, strlen($css));
        $this->assertMatchesRegularExpression('~\[data-slot="media-hero-art"\][^{]*\{[^}]*max-width:\s*100%~', $css);
        $this->assertMatchesRegularExpression('~\[data-slot="media-card-art"\] img[^{]*\{[^}]*max-width:\s*100%~', $css);
        foreach (['media-grid', 'media-card', 'media-card-art', 'media-hero-art'] as $slot) {
            $this->assertStringContainsString('[data-slot="'.$slot.'"]', $css);
        }
        foreach (['callout', 'empty', 'pill'] as $slot) {
            $this->assertStringNotContainsString('[data-slot="'.$slot.'"]', $css);
        }
    }

    // Kills: a colour, a font or the old --lp- palette in either stylesheet (pages follow core's or Harbor's theme).
    public function testNoColourLiteralsFontsOrPalette(): void
    {
        foreach ([self::CSS, self::FALLBACK] as $file) {
            $css = self::stripComments(file_get_contents($file));
            $outsideVar = preg_replace('~var\(--[\w-]+,[^()]*(?:\([^()]*\)[^()]*)*\)~', 'var()', $css);
            $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideVar, basename($file));
            $this->assertDoesNotMatchRegularExpression('~(?:^|[;{\s])font(?:-[a-z]+)?\s*:~', $css, basename($file));
            $this->assertStringNotContainsString('--lp-', $css, basename($file));
        }
    }

    private function rule(string $css, string $selector): string
    {
        $this->assertMatchesRegularExpression('~(?:^|\})\s*'.preg_quote($selector, '~').'\s*\{([^}]*)\}~', $css, $selector);
        preg_match('~(?:^|\})\s*'.preg_quote($selector, '~').'\s*\{([^}]*)\}~', $css, $m);
        return $m[1];
    }
}
