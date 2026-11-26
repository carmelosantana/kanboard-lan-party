<?php
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) { http_response_code(404); exit; }

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\LanParty\Plugin;

/**
 * The three render modes: `core` (no Harbor loaded), `harbor20` (Harbor's Plugin reporting 2.0.0) and `harbor`
 * (Harbor >= Plugin::HARBOR_MIN). Harbor is "loaded" when the container's pluginLoader lists it, as at runtime.
 * A Harbor mode needs Harbor's class: without it the case is skipped with the reason, or fails when the
 * environment sets HARBOR_REQUIRED (host runs against the Harbor worktree).
 */
trait LanPartyHarborFixture
{
    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['core' => ['core'], 'harbor20' => ['harbor20'], 'harbor' => ['harbor']];
    }

    private function mode(string $mode): void
    {
        match ($mode) {
            'core' => $this->withoutHarbor(),
            'harbor20' => $this->withHarbor20(),
            'harbor' => $this->withHarbor(),
        };
    }

    private function withoutHarbor(): void
    {
        $this->listPlugins([]);
    }

    /**
     * Harbor 2.1's code reporting 2.0.0: kit() is true and harbor() false. Its ModuleLoader is still 2.1's and knows
     * `media`, so it never logs an unknown-module warning; tests assert the requested modules instead.
     */
    private function withHarbor20(): void
    {
        $this->requireHarbor(false);
        $harbor = new class($this->container) extends \Kanboard\Plugin\Harbor\Plugin {
            public function getPluginVersion(): string { return '2.0.0'; }
        };
        $harbor->initialize();
        $this->listPlugins(['Harbor' => $harbor]);
    }

    private function withHarbor(): void
    {
        $this->requireHarbor(true);
        $harbor = new \Kanboard\Plugin\Harbor\Plugin($this->container);
        $harbor->initialize();
        $this->listPlugins(['Harbor' => $harbor]);
    }

    private function requireHarbor(bool $current): void
    {
        $reason = null;
        if (! class_exists(\Kanboard\Plugin\Harbor\Plugin::class)) {
            $reason = 'Harbor is not installed beside LanParty';
        } elseif ($current && version_compare((new \Kanboard\Plugin\Harbor\Plugin($this->container))->getPluginVersion(), Plugin::HARBOR_MIN, '<')) {
            $reason = 'the installed Harbor is older than '.Plugin::HARBOR_MIN;
        }
        if ($reason === null) {
            return;
        }
        if (getenv('HARBOR_REQUIRED')) {
            $this->fail("HARBOR_REQUIRED is set but $reason.");
        }
        $this->markTestSkipped($reason.'.');
    }

    /** @param array<string, \Kanboard\Core\Plugin\Base> $plugins */
    private function listPlugins(array $plugins): void
    {
        unset($this->container['pluginLoader']);
        $this->container['pluginLoader'] = new class($this->container, $plugins) extends Loader {
            public function __construct($container, array $plugins)
            {
                parent::__construct($container);
                $this->plugins = $plugins;
            }
        };
    }

    /** PHPUnit keeps every test object; dropping the dispatcher frees the container Harbor's listeners hold. */
    private function releaseContainer(): void
    {
        $this->dispatcher = null;
        gc_collect_cycles();
    }
}
