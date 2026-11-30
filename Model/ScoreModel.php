<?php
namespace Kanboard\Plugin\LanParty\Model;

use Kanboard\Core\Base;

// Iframe score bridge and launcher score helpers.
class ScoreModel extends Base
{
    public const TABLE = 'lanparty_scores';
    public const RATE_LIMIT = 5;
    public const WEEK = 7 * 86400;
    public const META_MAX = 1024;
    public const LIMIT_MAX = 100;
    // Level fits VARCHAR(32), seed VARCHAR(64); both use the spec's character set.
    public const LEVEL_RE = '/^[A-Za-z0-9_.-]{0,32}$/D';
    public const SEED_RE = '/^[A-Za-z0-9_.-]{0,64}$/D';

    private ScoreService $scores;

    public function __construct($container, ?AgentFilter $agentFilter = null)
    {
        parent::__construct($container);
        $this->scores = $agentFilter === null && isset($container['lanpartyScores'])
            ? $container['lanpartyScores']
            : new ScoreService($container, $agentFilter);
    }

    public function submit(array $game, int $userId, mixed $score, ?string $level, ?string $seed, mixed $meta, ?int $now = null, mixed $mode = null): array
    {
        if (empty($game['scoring'])) {
            throw new ScoreRejected('unavailable', 'This game does not keep scores.');
        }
        $player = $this->scores->playerFields($userId);
        $mode = $this->store($game, $userId, $score, $level, $seed, $meta, $now ?? time(), $mode, $player);
        return $this->accepted($game, $userId, $mode, $player['list']);
    }

    /**
     * submit() for the bridge: needs an unused run token for this player and game (RunModel::claim), and returns
     * the next one as `run`. The token is used up only when the score is stored. Rank and best are read after the
     * commit: AgentFilter swallows a SQL error, and PicoDb rolls back the open transaction on one.
     */
    public function submitRun(array $game, int $userId, mixed $run, mixed $score, ?string $level, ?string $seed, mixed $meta, ?int $now = null, mixed $mode = null): array
    {
        $now ??= time();
        if (empty($game['scoring'])) {
            throw new ScoreRejected('unavailable', 'This game does not keep scores.');
        }
        $runs = new RunModel($this->container);
        $slug = (string) $game['slug'];
        $player = $this->scores->playerFields($userId);
        $this->db->startTransaction();
        try {
            $runs->claim($userId, $slug, $run, (int) ($game['scoring']['min_seconds'] ?? 0), $now);
            $mode = $this->store($game, $userId, $score, $level, $seed, $meta, $now, $mode, $player);
            $next = $runs->issue($userId, $slug, $now);
        } catch (\Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }
        $this->db->closeTransaction();
        return $this->accepted($game, $userId, $mode, $player['list']) + ['run' => $next];
    }

    private function accepted(array $game, int $userId, string $mode, string $list): array
    {
        $result = $this->scores->rankedResult($game, $userId, $mode, $game['scoring']['ruleset'] ?? '1', $list);
        // The iframe contract exposes ranks on the Humans board only.
        return ['accepted' => true, 'rank' => $list === 'humans' ? $result['rank'] : 0, 'best' => $result['best']];
    }

    // Validates and inserts one score row and returns its mode, or throws ScoreRejected.
    private function store(
        array $game, int $userId, mixed $score, ?string $level, ?string $seed, mixed $meta, int $now, mixed $mode, array $player
    ): string
    {
        $slug = (string) $game['slug'];
        $max = (int) $game['scoring']['max'];

        if (! is_int($score) || $score < 0 || $score > $max) {
            throw new ScoreRejected('bad_request', 'Score must be a whole number from 0 to '.$max.'.');
        }
        $modes = array_column($game['scoring']['modes'] ?? [], 'id') ?: [''];
        $mode ??= $modes[0];
        if (! in_array($mode, $modes, true)) {
            throw new ScoreRejected('bad_request', 'Invalid mode.');
        }
        if ($level !== null && ! preg_match(self::LEVEL_RE, $level)) {
            throw new ScoreRejected('bad_request', 'Invalid level.');
        }
        if ($seed !== null && ! preg_match(self::SEED_RE, $seed)) {
            throw new ScoreRejected('bad_request', 'Invalid seed.');
        }
        $metaJson = null;
        if ($meta !== null) {
            try {
                $metaJson = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException $e) {
                throw new ScoreRejected('bad_request', 'Meta must be JSON.');
            }
            if (strlen($metaJson) > self::META_MAX) {
                throw new ScoreRejected('bad_request', 'Meta must be at most 1 KB.');
            }
        }

        $last = $this->db->table(self::TABLE)
            ->eq('user_id', $userId)
            ->eq('game_slug', $slug)
            ->findOneColumn('MAX(created_at) AS last_at');
        if ($last !== null && $last !== false && $now - (int) $last < self::RATE_LIMIT) {
            throw new ScoreRejected('rate_limited', 'Slow down: one score every '.self::RATE_LIMIT.' seconds.');
        }

        $this->scores->insertRow([
            'game_slug' => $slug,
            'user_id' => $userId,
            'score' => $score,
            'mode' => $mode,
            'season' => $game['scoring']['ruleset'] ?? '1',
            'trust' => 'client',
            'eligible' => 1,
            'level' => $level === '' ? null : $level,
            'seed' => $seed === '' ? null : $seed,
            'meta' => $metaJson,
            'created_at' => $now,
        ] + $player);
        return $mode;
    }

    public function leaderboard(array $game, string $period = 'all', int $limit = 10, ?int $now = null): array
    {
        if (empty($game['scoring'])) {
            return [];
        }
        $scoring = $game['scoring'];
        $since = $period === 'week' ? ($now ?? time()) - self::WEEK : null;
        $rows = $this->scores->top(
            $game['slug'], $scoring['modes'][0]['id'] ?? '', $scoring['ruleset'] ?? '1', 'humans',
            max(1, min(self::LIMIT_MAX, $limit)), $since, $scoring
        );
        $bridgeFields = array_flip(['rank', 'user_id', 'name', 'score', 'level', 'date']);
        return array_map(fn (array $row) => array_intersect_key($row, $bridgeFields), $rows);
    }

    /** The user's best for the default mode and current season, optionally for one level. */
    public function best(string $slug, int $userId, string $order, ?string $level = null): ?int
    {
        return $this->scores->best($slug, $userId, level: $level, order: $order);
    }

    /** Admin moderation: deletes one player's scores for a game, or the whole board when $userId is null. */
    public function remove(string $slug, ?int $userId = null): int
    {
        // A PicoDb query is spent once run, so count and delete each get their own.
        $query = function () use ($slug, $userId) {
            $q = $this->db->table(self::TABLE)->eq('game_slug', $slug);
            return $userId === null ? $q : $q->eq('user_id', $userId);
        };
        $count = $query()->count();
        $query()->remove();
        return $count;
    }

    /** id => display name of everyone with a score, for the moderation page. */
    public function players(): array
    {
        $ids = array_map('intval', $this->db->table(self::TABLE)->distinct('user_id')->findAllByColumn('user_id'));
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach ($this->db->table('users')->columns('id', 'name', 'username')->in('id', $ids)->asc('username')->findAll() as $u) {
            $names[(int) $u['id']] = ($u['name'] ?? '') !== '' ? $u['name'] : $u['username'];
        }
        return $names;
    }

    public function playedSlugs(int $userId): array
    {
        return array_values(array_unique($this->db->table(self::TABLE)->eq('user_id', $userId)->findAllByColumn('game_slug')));
    }

    /**
     * Slugs with plays since $since, most played first (ties by slug), so the launcher can skip ones that are no
     * longer listed. Agents are left out so they cannot steer the launcher hero.
     * @return list<string>
     */
    public function mostPlayedSlugsSince(int $since): array
    {
        $counts = $this->db->table(self::TABLE)
            ->columns('game_slug', 'COUNT(*) AS plays')
            ->gte('created_at', $since)
            ->eq('list', 'humans')
            ->groupBy('game_slug')
            ->findAll();
        usort($counts, fn ($a, $b) => [(int) $b['plays'], $a['game_slug']] <=> [(int) $a['plays'], $b['game_slug']]);
        return array_column($counts, 'game_slug');
    }
}
