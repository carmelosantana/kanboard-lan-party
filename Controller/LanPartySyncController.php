<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

final class LanPartySyncController extends BaseController
{
    public function index(): void
    {
        $this->render($this->request->getStringParam('slug'));
    }

    public function update(): void
    {
        if (!$this->request->isPost() || !$this->userSession->getId()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $input = function ($name) {
            $value = $this->request->getRawValue($name);
            return is_string($value) ? $value : '';
        };
        $user = $this->userSession->getId();
        $slug = $input('slug');
        $peer = $input('peer');
        $sync = $this->lanpartySync;
        $entry = $sync->options($user,$slug)[$peer] ?? null;
        if (!$entry || $entry['game_id'] !== $input('game_id') || $entry['link_id'] !== $input('link_id')) {
            throw new AccessForbiddenException();
        }
        $command = $input('command');
        $result = match ($command) {
            'allow', 'disable' => $sync->allow($peer,$user,$slug,$command === 'allow',$entry)
                ? ['notice'=>true] : ['error'=>'forbidden'],
            'sync' => $sync->sync($peer,$user,$slug),
            'home','local' => $sync->sync($peer,$user,$slug,$command,$input('choice')),
            default => throw new AccessForbiddenException(),
        };
        $this->render($slug,$peer,$result);
    }

    private function render(string $slug, string $selected = '', array $result = []): void
    {
        if (!$this->userSession->getId()) {
            throw new AccessForbiddenException();
        }
        $game = $this->gameRegistry->get($slug);
        if (!$game) {
            throw new PageNotFoundException();
        }
        $copy = require __DIR__.'/../Locale/en_US/federation.php';
        $options = $this->lanpartySync->options($this->userSession->getId(),$slug);
        $origin = $this->lanpartyDirectory->origin;
        $this->response->html($this->helper->layout->app('LanParty:launcher/sync',
            ['title'=>$copy['saves.heading']] + compact('game','slug','copy','origin','options','selected','result')));
    }
}
