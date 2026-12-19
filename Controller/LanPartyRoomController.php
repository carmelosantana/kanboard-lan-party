<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

final class LanPartyRoomController extends BaseController
{
    public function index(): void
    {
        $this->render($this->request->getStringParam('slug'),$this->request->getStringParam('peer'),
            $this->request->getStringParam('room'));
    }

    public function update(): void
    {
        if (!$this->request->isPost() || !$this->userSession->getId()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $value = function ($name) {
            $raw = $this->request->getRawValue($name);
            return is_string($raw) ? $raw : '';
        };
        $user = $this->userSession->getId();
        $peer = $value('peer');
        $slug = $value('slug');
        $room = $value('room');
        $rooms = $this->lanpartyRooms;
        if ($value('command') === 'close') {
            if (!$rooms->close($user,$room)) {
                throw new AccessForbiddenException();
            }
            $this->lanpartyOutbox->onActivity($this->lanpartyTransport,time());
            $this->render($slug);
            return;
        }
        $key = 'lp_room_'.hash('sha256',json_encode([$user,$peer,$room,$slug]));
        $mapping = $rooms->compatible($peer,$slug);
        if (!$mapping && $value('command') === 'join') {
            session_remove($key);
            $this->render($slug,$peer,$room,null,true);
            return;
        }
        $player = $this->lanpartyFriends->player($user);
        if (!$mapping || !$player) {
            throw new AccessForbiddenException();
        }
        $handoff = null;
        $joinFailed = false;
        switch ($value('command')) {
            case 'create':
                $room = $rooms->create($user,$slug,$mapping['game_id'],$mapping['protocol']);
                if ($room) {
                    $this->lanpartyInbox->refresh($user,$slug,$room,$mapping['protocol']);
                }
                break;
            case 'join':
                $retry = session_get($key);
                if (!is_array($retry) || $retry['expires'] <= time()) {
                    $retry = ['attempt'=>bin2hex(random_bytes(16)),'proof'=>bin2hex(random_bytes(32)),'expires'=>time()+30];
                    session_set($key,$retry);
                }
                $handoff = $rooms->reserve($peer,$player,$room,$slug,$retry,$retryable);
                $joinFailed = $handoff === null;
                if ($joinFailed && !$retryable) {
                    session_remove($key);
                }
                break;
            case 'leave':
                if (!$rooms->leave($peer,$player,$room,$slug)) {
                    throw new AccessForbiddenException();
                }
                session_remove($key);
                $room = '';
                break;
            case 'invite':
                if (!in_array($room,$rooms->owned($user,$slug),true)) {
                    throw new AccessForbiddenException();
                }
                $invite = $this->lanpartyInbox->send($peer,$user,$value('player'),$mapping+['room'=>$room]);
                if (!$invite) {
                    throw new AccessForbiddenException();
                }
                $this->lanpartyOutbox->onActivity($this->lanpartyTransport,time(),$invite);
                break;
            default:
                throw new AccessForbiddenException();
        }
        $this->render($slug,$peer,$room ?? '',$handoff,$joinFailed);
    }

    private function render(string $slug, string $peer = '', string $room = '', ?array $handoff = null,
        bool $joinFailed = false): void
    {
        $user = $this->userSession->getId();
        if (!$user || !$this->gameRegistry->get($slug)) {
            throw new PageNotFoundException();
        }
        $copy = require __DIR__.'/../Locale/en_US/federation.php';
        $hosts = [];
        $friends = [];
        foreach ($this->lanpartyDirectory->active() as $host) {
            if ($mapping = $this->lanpartyRooms->compatible($host,$slug)) {
                $hosts[$host] = $mapping;
            }
        }
        foreach ($this->lanpartyFriends->contacts($user) as $contact) {
            if (isset($hosts[$contact['peer']]) && $this->lanpartyFriends->mutual($contact['peer'],$user,$contact['player'])) {
                $friends[] = $contact;
            }
        }
        $owned = $this->lanpartyRooms->owned($user,$slug);
        $launch = $this->gameRegistry->get($slug)['launch'] ?? null;
        $this->response->html($this->helper->layout->app('LanParty:launcher/room',
            ['title'=>$copy['rooms.heading']] + compact('slug','copy','launch','hosts','friends','owned','room','peer','handoff','joinFailed')));
    }
}
