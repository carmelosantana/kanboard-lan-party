<?php
namespace Kanboard\Plugin\LanPartyPilot\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\LanPartyPilot\Model\PilotSignaling;
use Kanboard\Core\Controller\AccessForbiddenException;

final class PilotMatchController extends BaseController
{
    public function turn(): void { $this->launch('turn-race'); }
    public function direct(): void { $this->launch('direct-race'); }
    public function turnEntry(): void { $this->enter('turn-race'); }
    public function directEntry(): void { $this->enter('direct-race'); }

    private function input(string $name): string
    {
        $value = $this->request->getRawValue($name);
        return is_string($value) ? $value : '';
    }

    private function launch(string $slug): void
    {
        $user = $this->userSession->getId();
        if (!$user || !$this->gameRegistry->get($slug)) {
            throw new AccessForbiddenException();
        }
        $invite = $this->request->isPost() ? $this->input('invite') : $this->request->getStringParam('invite');
        if ($invite !== '') {
            $this->challenge($slug,$user,$invite);
            return;
        }
        $owned = $this->lanpartyRooms->owned($user,$slug);
        $room = $this->request->getStringParam('room',$owned[0] ?? '');
        if (!in_array($room,$owned,true)) {
            $this->response->redirect($this->helper->url->to('LanPartyRoomController','index',['plugin'=>'LanParty','slug'=>$slug]));
            return;
        }
        $this->page($slug,$room,0);
    }

    private function challenge(string $slug, int $user, string $invite): void
    {
        $offer = $this->lanpartyInbox->challenge($user,$slug,$invite);
        if (!$offer || $offer['protocol'] !== $slug.'/1') {
            throw new AccessForbiddenException();
        }
        if (!$this->request->isPost()) {
            $copy = $this->lanpartyCopy;
            $this->response->html($this->helper->layout->app('LanPartyPilot:challenge',
                ['title'=>$copy['rooms.heading']]+compact('slug','invite','offer','copy')));
            return;
        }
        $this->checkCSRFForm();
        $room = $this->lanpartyRooms->create($user,$slug,$offer['game_id'],$offer['protocol'],$offer['mode']);
        if (!$room) {
            throw new AccessForbiddenException();
        }
        $this->pilotMatch->challenge($room,$offer);
        $this->response->redirect($this->helper->url->to('LanPartyRoomController','index',
            ['plugin'=>'LanParty','room'=>$room,'slug'=>$slug]));
    }

    private function enter(string $slug): void
    {
        $this->response->withHeader('Cache-Control','no-store');
        if ($this->request->getMethod() === 'GET') {
            $room = $this->request->getStringParam('room');
            $roster = $this->lanpartyRooms->roster($room) ?? $this->pilotMatch->completed($room);
            if (!$roster || $roster['game'] !== $slug || !$this->pilotSession->member($room,$roster,0)) {
                throw new AccessForbiddenException();
            }
            $this->page($slug,$room,1);
            return;
        }
        $room = $this->input('room');
        $attempt = $this->input('attempt');
        if (!$this->request->isPost() || !$this->lanpartyRooms->redeem($room,$slug,$attempt,$this->input('proof'))) {
            throw new AccessForbiddenException();
        }
        $this->pilotSession->admit($room,$slug,$attempt);
        $action = $slug === 'direct-race' ? 'directEntry' : 'turnEntry';
        $this->response->redirect($this->helper->url->to('PilotMatchController',$action,
            ['plugin'=>'LanPartyPilot','room'=>$room]));
    }

    private function directPolicy(): array
    {
        $policy = (string) getenv('LANPARTY_PILOT_POLICY');
        if ($policy === 'relay-only') {
            return ['relay-only',''];
        }
        $stun = PilotSignaling::stun((string) getenv('LANPARTY_PILOT_STUN'));
        return $stun !== null && in_array($policy,['','direct'],true) ? ['direct',$stun] : ['disabled',''];
    }

    private function page(string $slug,string $room,int $seat): void
    {
        $copy = $this->lanpartyCopy;
        $csrf = $this->token->getReusableCSRFToken();
        $endpoint = $this->helper->url->to('PilotMatchController','action',['plugin'=>'LanPartyPilot']);
        [$policy,$stun] = $slug === 'direct-race' ? $this->directPolicy() : ['server',''];
        $roomUrl = $seat === 0 ? $this->helper->url->to('LanPartyRoomController','index',['plugin'=>'LanParty','slug'=>$slug]) : '';
        $this->response->withHeader('Cache-Control','no-store');
        $this->response->html($this->template->render('LanPartyPilot:play',
            compact('copy','slug','room','seat','csrf','endpoint','policy','stun','roomUrl')));
    }

    public function action(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();
        $this->response->withHeader('Cache-Control','no-store');
        $room = $this->input('room');
        $roster = $this->lanpartyRooms->roster($room) ?? $this->pilotMatch->completed($room);
        $user = (int) $this->userSession->getId();
        $member = $roster ? $this->pilotSession->member($room,$roster,$user) : null;
        if (!$member) {
            $this->response->json(['error'=>'forbidden'],403);
            return;
        }
        $this->response->json($this->play($room,$roster,$member));
    }

    private function play(string $room,array $roster,string $member): array
    {
        $command = $this->input('command');
        $game = $this->pilotMatch;
        $slug = $roster['game'];
        $error = ['error'=>'forbidden'];
        if (isset($roster['finished_at'])) {
            if ($command !== 'status') {
                return $error;
            }
            $game->publish($roster,$this->container);
            return ['ok'=>true,'state'=>$roster['state'],'consent'=>null];
        }
        if ($command === 'leave') {
            $this->pilotSession->forget($room);
            return ['ok'=>$this->lanpartyRooms->exit($room,$member)];
        }
        if (str_starts_with($member,'owner:') && $command === 'status') {
            $this->lanpartyInbox->refresh((int) $this->userSession->getId(),$slug,$room,$slug.'/1');
        }
        $match = $roster['members'][1] ?? null;
        if (!$match) {
            return $command === 'status' ? ['ok'=>true,'state'=>null,'consent'=>null] : $error;
        }
        $direct = $slug === 'direct-race';
        $state = $game->state($match,$member);
        if (!$state) {
            return $error;
        }
        $consent = null;
        $extra = [];
        if ($direct) {
            if ($this->directPolicy()[0] !== 'direct') {
                $this->lanpartyRooms->exit($room,$member);
                return $error;
            }
            $broker = $this->pilotSignaling;
            $attempt = $this->input('attempt');
            $consent = match ($command) {
                'status' => $broker->open($room,$member),
                'vote' => $broker->vote($room,$member,$attempt,$this->input('answer')),
                'send','receive','move' => $broker->status($room,$member,$attempt),
                default => null,
            };
            if (!$consent || (!in_array($command,['status','vote'],true) && !$consent['authorized'])) {
                return $error;
            }
            if ($command === 'send') {
                $raw = $this->input('message');
                $data = strlen($raw) <= 32768 ? json_decode($raw,true,8) : null;
                if (!is_array($data) || !$broker->send($room,$member,$attempt,$data)) {
                    return $error;
                }
            } elseif ($command === 'receive') {
                $extra['message'] = $broker->receive($room,$member,$attempt);
            }
        } elseif (!in_array($command,['status','move'],true)) {
            return $error;
        }
        if ($command === 'move') {
            $turn = $this->input('turn');
            $step = $this->input('step');
            if (!preg_match('/^(0|[1-9][0-9]?)$/D',$turn) || !preg_match('/^[123]$/D',$step)) {
                return ['error'=>'bad_request'];
            }
            $state = $direct ? $game->direct($match,$member,(int) $turn,(int) $step)
                : $game->move($match,$member,(int) $turn,(int) $step);
            if (!$state) {
                return ['error'=>'conflict'];
            }
        }
        if ($state['winner'] !== null) {
            $this->lanpartyRooms->finish($room,$slug,['attempt'=>$match]);
            $round = $game->completed($room);
            if (!$round) {
                return $error;
            }
            $game->publish($round,$this->container);
        }
        return ['ok'=>true,'state'=>$state,'consent'=>$consent]+$extra;
    }
}
