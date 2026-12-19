<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\LanParty\Model\SharedBoard;

final class LanPartyPeersController extends BaseController
{
    public function index(): void
    {
        if (!$this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
        $this->render();
    }

    public function update(): void
    {
        if (!$this->userSession->isAdmin() || !$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $input = fn ($key) => trim((string) $this->request->getRawValue($key));
        $peer = $input('origin');
        $result = null;
        try {
            $directory = $this->lanpartyDirectory;
            switch ($input('command')) {
                case 'approve':
                    if ($input('verified') !== '1') {
                        throw new AccessForbiddenException();
                    }
                    $raw = $input('invitation');
                    $invite = $raw === '' ? null : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                    if ($raw !== '' && !is_array($invite)) {
                        throw new \InvalidArgumentException();
                    }
                    $result = $directory->approve($peer, $invite, time());
                    break;
                case 'revoke':
                    $directory->revoke($peer, time());
                    break;
                case 'map':
                    $slug = $input('slug');
                    $prior = $directory->mappings($peer)[$slug] ?? null;
                    $protocols = array_map('trim', explode(',', $input('protocols')));
                    $directory->map($peer, $slug, $input('game_id'), $protocols);
                    if (in_array(SharedBoard::PROTOCOL, $prior['protocols'] ?? [], true)
                        && ($prior['game_id'] !== $input('game_id') || !in_array(SharedBoard::PROTOCOL, $protocols, true))) {
                        $this->lanpartySharedBoard->withdraw($peer, $prior['game_id']);
                    }
                    break;
                case 'games.list':
                    $result = $directory->discover($peer);
                    break;
                case 'score.verifier':
                    $this->lanpartySharedBoard->setVerifier($peer, $input('game_id'), $input('ruleset'), $input('enabled') === '1');
                    break;
                case 'score.verify':
                    $this->lanpartySharedBoard->verify($input('run_id'), $input('evidence_ref'));
                    break;
                case 'score.delist':
                    $this->lanpartySharedBoard->delist($input('run_id'));
                    break;
                case 'retry':
                    $this->lanpartyOutbox->drain([$this->lanpartyTransport, 'exchange'], time());
                    break;
                default:
                    throw new \InvalidArgumentException();
            }
        } catch (\JsonException|\InvalidArgumentException $e) {
            $this->flash->failure(t('Invalid parameters'));
        }
        $this->render($result);
    }

    private function render(?array $result = null): void
    {
        $copy = require __DIR__.'/../Locale/en_US/federation.php';
        $peers = [];
        foreach ($this->lanpartyPeers->query('SELECT * FROM lanparty_peers ORDER BY peer') as $row) {
            $peers[$row['peer']] = [
                'status'=>$row['revoked'] ? 'revoked' : ($row['approved'] ? 'approved' : 'pending'),
                'games'=>$this->lanpartyDirectory->mappings($row['peer']),
            ];
        }
        $pending = (int) $this->lanpartyPeers->query('SELECT COUNT(*) FROM lanparty_outbox WHERE due_at>=0')->fetchColumn();
        $failed = (int) $this->lanpartyPeers->query('SELECT COUNT(*) FROM lanparty_outbox WHERE due_at<0')->fetchColumn();
        $games = $this->gameRegistry->all();
        $verifiers = [];
        $runs = [];
        if (isset($this->container['lanpartySharedBoard'])) {
            $board = $this->lanpartySharedBoard;
            foreach ($board->games() as $id=>$entry) {
                $ruleset = $entry['game']['scoring']['ruleset'];
                foreach ($entry['peers'] as $peer) {
                    $verifiers[$peer][$id] = [
                        'ruleset'=>$ruleset, 'approved'=>$board->approval($peer,$id,$ruleset) !== null,
                    ];
                }
            }
            $runs = $board->moderation();
        }
        $this->response->html($this->helper->layout->config('LanParty:config/peers',
            ['title'=>$copy['peers.heading']] + compact('peers','failed','games','pending','result','copy','verifiers','runs')));
    }
}
