<?php
namespace Kanboard\Plugin\LanParty\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\LanParty\Plugin;

/**
 * The bridge to Harbor's kit. Checked at render time, never in initialize(): plugins initialize in directory order.
 * kit() is true when any Harbor is loaded (components delegate to it); harbor() when Harbor >= HARBOR_MIN is loaded
 * (its media module styles the launcher, so the fallback stylesheet stays off).
 */
class LanPartyKitHelper extends Base
{
    /** Loaded, not merely present: a disabled, incompatible or failed Harbor is absent. */
    private function loaded(): ?\Kanboard\Core\Plugin\Base
    {
        $plugins = isset($this->container['pluginLoader']) ? $this->container['pluginLoader']->getPlugins() : [];
        return $plugins['Harbor'] ?? null;
    }

    public function kit(): bool
    {
        return $this->loaded() !== null;
    }

    public function harbor(): bool
    {
        $harbor = $this->loaded();
        return $harbor !== null && version_compare($harbor->getPluginVersion(), Plugin::HARBOR_MIN, '>=');
    }
}
