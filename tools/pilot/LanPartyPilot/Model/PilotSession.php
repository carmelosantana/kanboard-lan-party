<?php
namespace Kanboard\Plugin\LanPartyPilot\Model;

final class PilotSession
{
    public function admit(string $room, string $slug, string $member): void
    {
        session_set('lp_pilot_'.$room, ['slug'=>$slug,'member'=>$member,'until'=>time()+3600]);
    }

    public function member(string $room, array $roster, int $user): ?string
    {
        $entry = session_get('lp_pilot_'.$room);
        if ($entry && $entry['until'] > time() && $entry['slug'] === $roster['game']
            && ($roster['members'][1] ?? null) === $entry['member']) {
            return $entry['member'];
        }
        return $user > 0 && $roster['members'][0] === 'owner:'.$user ? 'owner:'.$user : null;
    }

    public function forget(string $room): void
    {
        session_remove('lp_pilot_'.$room);
    }
}
