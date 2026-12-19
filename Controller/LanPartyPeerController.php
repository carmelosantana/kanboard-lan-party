<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\LanParty\Model\PeerDispatcher;

final class LanPartyPeerController extends BaseController
{
    public function exchange(): void
    {
        if (!$this->request->isPost()) {
            $this->response->json(['error'=>'method'], 405);
            return;
        }
        // Non-HTTP FastCGI parameters set by the trusted client certificate terminator.
        $peer = $this->request->getServerVariable('LANPARTY_TLS_PEER');
        if ($peer === '' || $this->request->getServerVariable('LANPARTY_TLS_VERIFY') !== 'SUCCESS') {
            $this->response->json(['error'=>'forbidden'], 403);
            return;
        }
        if ((int) $this->request->getServerVariable('CONTENT_LENGTH') > PeerDispatcher::MAX_BYTES) {
            $this->response->json(['error'=>'too_large'], 413);
            return;
        }
        $body = file_get_contents('php://input', false, null, 0, PeerDispatcher::MAX_BYTES + 1);
        try {
            $result = $this->lanpartyDispatcher->receive($peer, (string) $body, time());
        } catch (\Throwable $e) {
            $this->response->json(['error'=>'unavailable'], 503);
            return;
        }
        $this->response->json($result, match ($result['error'] ?? null) {
            null => 200, 'forbidden' => 403, 'too_large' => 413, 'conflict', 'replay' => 409, default => 400,
        });
    }
}
