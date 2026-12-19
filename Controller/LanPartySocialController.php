<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

final class LanPartySocialController extends BaseController
{
    public function index(): void
    {
        $this->render();
    }

    private function input(string $name): string
    {
        $value = $this->request->getRawValue($name);
        return is_string($value) ? trim($value) : '';
    }

    public function update(): void
    {
        $user = $this->userSession->getId();
        if (!$user || !$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();
        $command = $this->input('command');
        $inbox = $this->lanpartyInbox;
        if ($command === 'refresh') {
            $this->response->json(['ok'=>$inbox->refresh($user,$this->input('slug'))]);
            return;
        }
        $friends = $this->lanpartyFriends;
        $peer = $this->input('peer');
        $player = $this->input('player');
        $id = $this->input('invite_id');
        $accepted = null;
        switch ($command) {
            case 'settings':
                $inbox->settings($user,$this->input('enabled') === '1',$this->input('hidden') === '1');
                $success = true;
                break;
            case 'challenge':
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$this->input('deadline'),new \DateTimeZone('UTC'));
                $success = $date && $date->format('Y-m-d\TH:i') === $this->input('deadline')
                    && $inbox->send($peer,$user,$player,[
                        'game_id'=>$this->input('game_id'),'protocol'=>$this->input('protocol'),
                        'ruleset'=>$this->input('ruleset'),'mode'=>$this->input('mode'),
                        'level'=>$this->input('level'),'seed'=>$this->input('seed'),'deadline'=>$date->getTimestamp(),
                    ]);
                break;
            case 'accept':
                $accepted = $inbox->answer($user,$id,true);
                $success = $accepted !== null;
                break;
            default:
                $success = match ($command) {
                    'player' => $friends->player($user),
                    'request' => $friends->request($peer,$user,$player),
                    'befriend' => $friends->accept($peer,$user,$player),
                    'remove','block' => $friends->remove($peer,$user,$player,$command === 'block'),
                    'unblock' => $friends->unblock($peer,$user,$player),
                    'decline' => $inbox->answer($user,$id,false),
                    'cancel' => $inbox->cancel($user,$id),
                    default => throw new AccessForbiddenException(),
                };
        }
        if ($success && in_array($command,['request','befriend','remove','block','challenge','cancel'],true)) {
            $this->lanpartyOutbox->onActivity($this->lanpartyTransport,time());
        }
        $this->render(!$success,$accepted);
    }

    private function render(bool $failed = false, ?array $accepted = null): void
    {
        $user = $this->userSession->getId();
        if (!$user) {
            throw new AccessForbiddenException();
        }
        $copy = require __DIR__.'/../Locale/en_US/federation.php';
        $csrf = $this->token->getReusableCSRFToken();
        $hosts = $this->lanpartyDirectory->active();
        $origin = $this->lanpartyDirectory->origin;
        $player = $this->lanpartyFriends->knownPlayer($user);
        $contacts = $this->lanpartyFriends->contacts($user);
        $inbox = $this->lanpartyInbox;
        $preferences = $inbox->preferences($user);
        $activity = $challenges = [];
        foreach ($contacts as $friend) {
            $peer = $friend['peer'];
            if (!$this->lanpartyFriends->mutual($peer,$user,$friend['player'])) {
                continue;
            }
            $status = $inbox->presence($peer,$user,$friend['player'],$ttl);
            if ($status) {
                $activity[] = compact('friend','status','ttl') + ['join'=>$this->join($peer,$status)];
            }
            foreach ($this->lanpartyDirectory->mappings($peer) as $slug=>$mapping) {
                $game = $this->gameRegistry->get($slug);
                $mapping['protocols'] = $inbox->challengeProtocols($peer,$slug,$mapping['protocols']);
                if ($mapping['protocols'] && ($game['scoring']['deterministic'] ?? false) === true) {
                    $challenges[$peer][$slug] = $mapping + ['rules'=>$game['scoring'],'title'=>$game['title']];
                }
            }
        }
        $invitations = $inbox->pending($user);
        $play = null;
        if ($accepted) {
            $offer = $accepted['offer'];
            $peer = $accepted['peer'];
            $slug = $this->lanpartyDirectory->resolve($peer,$offer['game_id'],$offer['protocol']);
            if (isset($offer['room'])) {
                $play = $this->join($peer,$offer);
            } elseif ($slug) {
                $play = ['LauncherController','game',['plugin'=>'LanParty','slug'=>$slug,'invite'=>$accepted['payload']['id']]];
            }
        }
        $this->response->html($this->helper->layout->app('LanParty:launcher/inbox',
            ['title'=>$copy['social.friends.heading']] + compact('copy','csrf','hosts','origin','player','contacts',
                'preferences','activity','challenges','invitations','failed','play')));
    }

    private function join(string $peer, array $offer): ?array
    {
        if (!isset($offer['room'])) {
            return null;
        }
        $slug = $this->lanpartyDirectory->resolve($peer,$offer['game_id'],$offer['protocol']);
        $map = $slug ? $this->lanpartyRooms->compatible($peer,$slug) : null;
        return $map && $map['protocol'] === $offer['protocol'] ? ['LanPartyRoomController','index',
            ['plugin'=>'LanParty','slug'=>$slug,'room'=>$offer['room'],'peer'=>$peer]] : null;
    }
}
