<?php
namespace Kanboard\Plugin\LanParty\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use PDO;
use PDOException;

class ScoreService extends Base
{
    private AgentFilter $agentFilter;

    public function __construct($container, ?AgentFilter $agentFilter = null)
    {
        parent::__construct($container);
        $this->agentFilter = $agentFilter ?? new AgentFilter($container);
    }

    /**
     * Record one server run. A repeated run_ref returns the first run's result regardless of
     * the retry's user or score. Rank and best reflect the current standings on that run's board.
     */
    public function record(string $game, int $userId, int $score, array $opts): array
    {
        $runRef = $opts['run_ref'] ?? null;
        if (! is_string($runRef) || trim($runRef) === '') {
            throw new ScoreRejected('bad_request', 'run_ref required');
        }
        if (mb_strlen($runRef) > 64) {
            throw new ScoreRejected('bad_request', 'Invalid run_ref.');
        }

        $manifest = $this->container['gameRegistry']->get($game);
        if ($manifest === null) {
            throw new ScoreRejected('bad_request', 'Unknown game.');
        }
        $repeat = $this->recordedResult($game, $runRef, $manifest);
        if ($repeat !== null) {
            return $repeat;
        }

        $scoring = $manifest['scoring'] ?? [];
        $launchOut = isset($manifest['launch']);
        $ruleset = $scoring['ruleset'] ?? '1';
        $season = $opts['season'] ?? ($launchOut ? null : $ruleset);
        if ($season === null || ($launchOut && is_string($season) && trim($season) === '')) {
            throw new ScoreRejected('bad_request', 'season required');
        }
        if (! is_string($season) || mb_strlen($season) > 32) {
            throw new ScoreRejected('bad_request', 'Invalid season.');
        }

        if ($score < 0 || (isset($scoring['max']) && $score > $scoring['max'])) {
            throw new ScoreRejected('bad_request', 'Score is out of range.');
        }
        $mode = $opts['mode'] ?? '';
        $modeIds = array_column($scoring['modes'] ?? [], 'id');
        if (! is_string($mode) || mb_strlen($mode) > 32 || ($modeIds !== [] && ! in_array($mode, $modeIds, true))) {
            throw new ScoreRejected('bad_request', 'Invalid mode.');
        }

        $level = $opts['level'] ?? null;
        if ($level !== null && (! is_string($level) || ! preg_match(ScoreModel::LEVEL_RE, $level))) {
            throw new ScoreRejected('bad_request', 'Invalid level.');
        }
        $meta = $opts['meta'] ?? null;
        if ($meta !== null) {
            try {
                $meta = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException $e) {
                throw new ScoreRejected('bad_request', 'Meta must be JSON.');
            }
            if (strlen($meta) > ScoreModel::META_MAX) {
                throw new ScoreRejected('bad_request', 'Meta must be at most 1 KB.');
            }
        }
        $finishedAt = $opts['finished_at'] ?? time();
        if (! is_int($finishedAt)) {
            throw new ScoreRejected('bad_request', 'Invalid finished_at.');
        }

        $player = $this->playerFields($userId, ($opts['bots'] ?? false) === true);
        $list = $player['list'];

        // record() opens its own transaction. Call it outside any open transaction.
        // PDO lets us inspect the constraint error after rolling back, including on Postgres.
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $this->insertRow([
                'game_slug' => $game,
                'user_id' => $userId,
                'score' => $score,
                'mode' => $mode,
                'season' => $season,
                'trust' => 'server',
                'eligible' => (int) (bool) ($opts['eligible'] ?? true),
                'run_ref' => $runRef,
                'level' => $level,
                'meta' => $meta,
                'created_at' => $finishedAt,
            ] + $player);

            $result = $this->rankedResult($pdo, $game, $userId, $mode, $season, $list, $manifest);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && str_starts_with((string) $e->getCode(), '23')) {
                // A concurrent insert can win after the lookup. Require the matching row before treating a constraint error as a repeat.
                $repeat = $this->recordedResult($game, $runRef, $manifest);
                if ($repeat !== null) {
                    return $repeat;
                }
            }
            throw $e;
        }

        return $result;
    }

    /** Resolve player fields before opening a transaction: a failed Agents query can roll it back. */
    public function playerFields(int $userId, bool $bots = false): array
    {
        $user = $this->userModel->getById($userId);
        if (empty($user)) {
            throw new ScoreRejected('bad_request', 'Unknown user.');
        }
        return [
            'list' => ($bots || $this->agentFilter->agentIds([$userId]) !== []) ? 'bots' : 'humans',
            'is_admin' => (int) ($user['role'] === Role::APP_ADMIN),
            'name_snapshot' => ($user['name'] ?? '') !== '' ? $user['name'] : $user['username'],
        ];
    }

    /** Internal write for validated rows. Uses the caller's transaction and propagates PDO errors. */
    public function insertRow(array $row): void
    {
        $insert = $this->db->getConnection()->prepare('INSERT INTO '.ScoreModel::TABLE.'
            (game_slug, user_id, score, mode, season, list, trust, eligible, is_admin, name_snapshot, run_ref, level, seed, meta, created_at)
            VALUES (:game_slug, :user_id, :score, :mode, :season, :list, :trust, :eligible, :is_admin, :name_snapshot, :run_ref, :level, :seed, :meta, :created_at)');
        $insert->execute($row + ['run_ref' => null, 'seed' => null]);
    }

    private function recordedResult(string $game, string $runRef, array $manifest): ?array
    {
        $row = $this->db->table(ScoreModel::TABLE)
            ->columns('game_slug', 'user_id', 'mode', 'season', 'list')
            ->eq('game_slug', $game)
            ->eq('run_ref', $runRef)
            ->findOne();
        if (empty($row)) {
            return null;
        }
        return $this->rankedResult($this->db->getConnection(), $row['game_slug'], (int) $row['user_id'],
            $row['mode'], $row['season'], $row['list'], $manifest);
    }

    private function rankedResult(
        PDO $pdo, string $game, int $userId, string $mode, string $season, string $list, array $manifest
    ): array {
        $order = $manifest['scoring']['order'] ?? 'high';
        $currentSeason = isset($manifest['launch']) || $season === ($manifest['scoring']['ruleset'] ?? '1');
        $agg = $order === 'low' ? 'MIN' : 'MAX';
        $direction = $order === 'low' ? 1 : -1;
        $filters = 'game_slug = ? AND mode = ? AND season = ? AND list = ? AND eligible = 1';
        $params = [$game, $mode, $season, $list];
        $table = ScoreModel::TABLE;
        $query = $pdo->prepare("SELECT s.user_id, b.best, MIN(s.created_at) AS first_at
            FROM $table s
            JOIN (SELECT user_id, $agg(score) AS best FROM $table WHERE $filters GROUP BY user_id) b
                ON b.user_id = s.user_id AND b.best = s.score
            JOIN users u ON u.id = s.user_id
            WHERE $filters".($currentSeason ? ' AND u.is_active = TRUE' : '').'
            GROUP BY s.user_id, b.best');
        $query->execute([...$params, ...$params]);

        $boardKey = ['list' => $list, 'season' => $season];
        $board = $query->fetchAll(PDO::FETCH_ASSOC);
        usort($board, fn ($a, $b) => [$direction * ((int) $a['best'] <=> (int) $b['best']), (int) $a['first_at'], (int) $a['user_id']]
            <=> [0, (int) $b['first_at'], (int) $b['user_id']]);
        foreach ($board as $index => $row) {
            if ((int) $row['user_id'] === $userId) {
                return ['rank' => $index + 1, 'best' => (int) $row['best']] + $boardKey;
            }
        }
        return ['rank' => 0, 'best' => null] + $boardKey;
    }
}
