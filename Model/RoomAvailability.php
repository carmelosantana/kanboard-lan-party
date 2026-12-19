<?php
namespace Kanboard\Plugin\LanParty\Model;

/** Local room authority. RoomService may extend this or supply its check as a callback.
 * $invitation is true when validating the host's own invite, false for Now Playing.
 * No network calls or seat allocation inside the check.
 */
class RoomAvailability
{
    public function __construct(
        private readonly ?\Closure $check = null,
        private readonly ?\Closure $adapter = null,
    ) {
    }

    public function compatible(string $peer, string $slug): ?array
    {
        return $this->adapter ? ($this->adapter)($peer,$slug) : null;
    }

    public function joinable(string $peer, int $hostUser, string $player, string $room,
        string $gameId, string $protocol, bool $invitation = false): bool
    {
        return $this->check !== null
            && ($this->check)($peer, $hostUser, $player, $room, $gameId, $protocol, $invitation) === true;
    }
}
