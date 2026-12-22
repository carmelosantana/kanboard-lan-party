<?php
namespace Kanboard\Plugin\LanParty\Model;

use Closure;

/**
 * Lets page views read from a peer without piling up on it. A peer gets one request at a time, an answer is
 * reused for a few seconds, and a peer that did not answer is left alone for a while. Nobody waits in line:
 * a reader who finds a request under way gets the last answer or none.
 */
final class PeerReads
{
    public const FRESH = 15;
    public const REST = 30;
    public const KEEP = 300;

    public function __construct(private string $dir, private ?Closure $clock = null)
    {
    }

    /** @param Closure():?array $ask Null when the peer did not answer. */
    public function read(string $peer, array $question, Closure $ask): ?array
    {
        $stem = $this->dir.'/'.hash('sha256', $peer);
        $file = $stem.'-'.hash('sha256', json_encode($question, JSON_THROW_ON_ERROR)).'.json';
        $kept = $this->kept($file);
        if ($kept && $this->now() - $kept['at'] < self::FRESH) {
            return $kept['rows'];
        }
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
        $lock = @fopen($stem.'.lock', 'c+');
        if (!$lock) {
            // Without the lock nothing limits the requests, so none is made.
            error_log('LanParty cannot write to '.$this->dir.', so shared boards on other hosts stay closed.');
            return null;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return $kept && $this->now() - $kept['at'] < self::KEEP ? $kept['rows'] : null;
            }
            // Someone may have finished asking while this reader opened the lock.
            $kept = $this->kept($file);
            if ($kept && $this->now() - $kept['at'] < self::FRESH) {
                return $kept['rows'];
            }
            if ($this->now() - (int) stream_get_contents($lock) < self::REST) {
                return null;
            }
            $rows = $ask();
            ftruncate($lock, 0);
            rewind($lock);
            if ($rows === null) {
                fwrite($lock, (string) $this->now());
                fflush($lock);
                return null;
            }
            foreach (glob($stem.'-*.json') as $old) {
                if ($this->now() - ($this->kept($old)['at'] ?? 0) > self::KEEP) {
                    @unlink($old);
                }
            }
            if (@file_put_contents($file.'.new', json_encode(['at' => $this->now(), 'rows' => $rows], JSON_THROW_ON_ERROR)) !== false) {
                @rename($file.'.new', $file);
            }
            return $rows;
        } finally {
            fclose($lock);
        }
    }

    private function kept(string $file): ?array
    {
        $kept = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_int($kept['at'] ?? null) && is_array($kept['rows'] ?? null) ? $kept : null;
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }
}
