<?php
namespace Kanboard\Plugin\LanParty\Helper;

use Closure;
use Kanboard\Core\Base;
use Kanboard\Plugin\LanParty\Plugin;

/**
 * The bridge to Harbor's kit. Checked at render time, never in initialize(): plugins initialize in directory order.
 * kit() is true when any Harbor is loaded (components delegate to it); harbor() when Harbor >= HARBOR_MIN is loaded
 * (its media module styles the launcher, so the fallback stylesheet stays off).
 *
 * The components take raw strings and escape them once. Without Harbor, LanParty:fallback/* renders the same
 * data-slot, data-tone and role, and callouts carry core's alert classes so core styles them.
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

    public function callout(string $title, string $body, string $tone = 'neutral'): string
    {
        return $this->kit()
            ? $this->helper->kit->callout($title, $body, $tone)
            : $this->template->render('LanParty:fallback/callout', compact('title', 'body', 'tone'));
    }

    /** Plain action text is escaped; a closure may render trusted template markup. */
    public function empty(string $title, string $body, string|Closure $actionHtml = ''): string
    {
        return $this->kit()
            ? $this->helper->kit->empty($title, $body, $actionHtml)
            : $this->template->render('LanParty:fallback/empty', compact('title', 'body', 'actionHtml'));
    }

    /** A stored score is an integer. scoring.display says how a person should read it. */
    public function score(array $scoring, int $score): string
    {
        $display = $scoring['display'] ?? null;
        return $display === null ? (string) $score
            : number_format($score / 10 ** $display['decimals'], $display['decimals'], '.', '').' '.$display['unit'];
    }

    public function pill(string $label, string $tone = 'neutral'): string
    {
        return $this->kit()
            ? $this->helper->kit->pill($label, $tone)
            : $this->template->render('LanParty:fallback/pill', compact('label', 'tone'));
    }
}
