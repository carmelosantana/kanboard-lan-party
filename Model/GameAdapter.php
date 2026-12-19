<?php
namespace Kanboard\Plugin\LanParty\Model;

use Closure;

// Registered by a trusted local game. Callbacks join the room transaction and must not call peers.
final class GameAdapter
{
    public function __construct(
        public readonly string $protocol,
        public readonly string $handoffPath,
        public readonly Closure $confirm,
        public readonly Closure $release,
        public readonly Closure $finish,
        public readonly ?string $mode = null,
        public readonly ?int $capacity = null,
        public readonly bool $autoStart = false,
    ) {
        if (!preg_match('~^/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D',$handoffPath)) {
            throw new \InvalidArgumentException();
        }
    }
}
