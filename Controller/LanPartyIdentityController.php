<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

final class LanPartyIdentityController extends BaseController
{
    private function signIn(): ?array
    {
        if (!$this->userSession->getId()) {
            throw new AccessForbiddenException();
        }
        $auth = session_get('lanparty_identity_auth');
        return ($auth['id'] ?? null) === $this->userSession->getId() ? $auth : null;
    }

    public function index(): void
    {
        $this->render($this->signIn());
    }

    public function update(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();
        $auth = $this->signIn();
        $input = function ($key) {
            $value = $this->request->getRawValue($key);
            return is_string($value) ? trim($value) : '';
        };
        $command = $input('command');
        if ($command === 'score.allow') {
            $ok = $this->lanpartySharedBoard->allow($this->userSession->getId(), $input('game_id'), $input('enabled') === '1');
            $this->render($auth, '', null, $ok ? null : 'federation.error.stale_revision');
            return;
        }
        $peer = $input('peer');
        $id = $input('link_id');
        $links = $this->lanpartyIdentity;
        $result = match ($command) {
            'begin' => $auth ? $links->begin($peer, $auth) : null,
            'claim' => $auth ? $links->claim($peer, $auth, $input('code')) : null,
            'confirm' => $auth && $links->confirm($peer, $auth, $id),
            'cancel' => $auth && $links->cancel($peer, $auth, $id),
            'unlink' => $links->unlink($peer, $this->userSession->getId(), $id),
            default => throw new AccessForbiddenException(),
        };
        $message = $command === 'unlink' ? 'identity.unlink.queued' : null;
        if (!$result) {
            $pending = $auth && $command === 'confirm' ? $links->pending($peer, $auth) : null;
            $message = $pending ? 'federation.error.stale_revision' : 'identity.link.expired';
        }
        $this->render($auth, $peer, $result['code'] ?? null, $message);
    }

    private function render(?array $auth, string $peer = '', ?string $code = null, ?string $message = null): void
    {
        $copy = require __DIR__.'/../Locale/en_US/federation.php';
        $origin = $this->lanpartyDirectory->origin;
        $this->lanpartyIdentity->expireClaims($this->userSession->getId());
        $hosts = [];
        foreach ($this->lanpartyDirectory->active() as $host) {
            $hosts[$host] = [
                'active'=>$this->lanpartyIdentity->active($host, $this->userSession->getId()),
                'pending'=>$auth ? $this->lanpartyIdentity->pending($host, $auth) : null,
                'code'=>$host === $peer ? $code : null,
            ];
        }
        $csrf = $this->token->getReusableCSRFToken();
        $sharing = isset($this->container['lanpartySharedBoard'])
            ? $this->lanpartySharedBoard->options($this->userSession->getId()) : [];
        $notice = $message ? sprintf($copy[$message], $peer) : null;
        $this->response->html($this->helper->layout->app('LanParty:launcher/identity',
            ['title'=>$copy['identity.heading']] + compact('copy','origin','hosts','auth','csrf','notice','sharing')));
    }
}
