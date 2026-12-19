<?php
namespace Kanboard\Plugin\LanParty\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use PDO;
use PDOException;

class ScoreService extends Base
{
    private const BOARD_FILTERS = 'game_slug = ? AND mode = ? AND season = ? AND list = ? AND eligible = 1';
    private AgentFilter $agentFilter;

    public function __construct($container, ?AgentFilter $agentFilter = null)
    {
        parent::__construct($container);
        $this->agentFilter = $agentFilter ?? new AgentFilter($container);
    }

    /**
     * Record one server run. A repeated run_ref returns the first run's result regardless of
     * the retry's user or score. Rank and best reflect the current standings on that run's board.
     * Server scores may be negative (a run that ends in debt); only the bridge refuses scores below 0.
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

        if (isset($scoring['max']) && $score > $scoring['max']) {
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
            $row = [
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
            ] + $player;
            $this->insertRow($row);
            if ($row['eligible'] && ($scoring['shared'] ?? false) === true && isset($this->container['lanpartySharedBoard'])) {
                $this->lanpartySharedBoard->record($row, $opts['attestation'] ?? null);
            }

            $result = $this->rankedResult($manifest, $userId, $mode, $season, $list);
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
            ->columns('user_id', 'mode', 'season', 'list')
            ->eq('game_slug', $game)
            ->eq('run_ref', $runRef)
            ->findOne();
        if (empty($row)) {
            return null;
        }
        return $this->rankedResult($manifest, (int) $row['user_id'], $row['mode'], $row['season'], $row['list']);
    }

    /** One ranked row per player, with level and badges from the run that first reached the best. */
    public function top(
        string $game, string $mode, string $season, string $list, int $limit, ?int $since = null, ?array $scoring = null
    ): array {
        $scoring ??= $this->scoring($game);
        $current = $season === ($scoring['ruleset'] ?? '1');
        $order = $scoring['order'] ?? 'high';
        $filters = self::BOARD_FILTERS.($since === null ? '' : ' AND created_at >= ?');
        $params = [$game, $mode, $season, $list];
        if ($since !== null) {
            $params[] = $since;
        }

        return $this->rankedRows($order, $current, $filters, $params, $limit);
    }

    /** Events rank by their own time window across seasons. */
    public function eventTop(array $event, string $game, string $mode, string $list, int $limit = PHP_INT_MAX): array
    {
        if ($event['game_slug'] !== null && $event['game_slug'] !== $game) {
            return [];
        }

        return $this->rankedRows(
            $this->scoring($game)['order'] ?? 'high',
            true,
            'game_slug = ? AND mode = ? AND list = ? AND eligible = 1 AND created_at >= ? AND created_at < ?',
            [$game, $mode, $list, (int) $event['starts_at'], (int) $event['ends_at']],
            $limit
        );
    }

    private function rankedRows(string $order, bool $current, string $filters, array $params, int $limit): array
    {
        $table = ScoreModel::TABLE;
        $bests = $this->bestsSql($order, $current, $filters);
        $name = $current ? "COALESCE(NULLIF(u.name, ''), u.username)" : "COALESCE(s.name_snapshot, '')";
        $rows = $this->select("SELECT b.*, $name AS name, s.level, s.trust, s.is_admin
            FROM ($bests) b
            JOIN $table s ON s.id = (SELECT MIN(id) FROM $table
                WHERE $filters AND user_id = b.user_id AND score = b.best AND created_at = b.first_at)
            JOIN users u ON u.id = s.user_id", [...$params, ...$params, ...$params])->fetchAll(PDO::FETCH_ASSOC);
        $this->sortBests($rows, $order);

        $out = [];
        foreach (array_slice($rows, 0, max(0, $limit)) as $index => $row) {
            $out[] = [
                'rank' => $index + 1,
                'user_id' => (int) $row['user_id'],
                'name' => $row['name'],
                'score' => (int) $row['best'],
                'level' => $row['level'],
                'date' => (int) $row['first_at'],
                'trust' => $row['trust'],
                'is_admin' => (int) $row['is_admin'],
            ];
        }
        return $out;
    }

    /** A player's personal best across lists. The bridge can also ask for a specific level. */
    public function best(
        string $game, int $userId, ?string $mode = null, ?string $season = null, ?string $level = null, ?string $order = null
    ): ?int {
        $scoring = $this->scoring($game);
        $current = $scoring['ruleset'] ?? '1';
        $mode ??= $scoring['modes'][0]['id'] ?? '';
        $season ??= $current;
        $agg = ($order ?? $scoring['order'] ?? 'high') === 'low' ? 'MIN' : 'MAX';
        $table = ScoreModel::TABLE;
        $sql = "SELECT $agg(s.score) FROM $table s JOIN users u ON u.id = s.user_id
            WHERE s.game_slug = ? AND s.user_id = ? AND s.mode = ? AND s.season = ? AND s.eligible = 1"
            .($season === $current ? ' AND u.is_active = TRUE' : '');
        $params = [$game, $userId, $mode, $season];
        if ($level !== null) {
            $sql .= ' AND s.level = ?';
            $params[] = $level;
        }
        $best = $this->select($sql, $params)->fetchColumn();
        return $best === null || $best === false ? null : (int) $best;
    }

    /** The current ruleset is selectable even before its first score. */
    public function seasons(string $game): array
    {
        $current = $this->scoring($game)['ruleset'] ?? '1';
        $past = $this->db->table(ScoreModel::TABLE)->distinct('season')
            ->eq('game_slug', $game)->neq('season', $current)->desc('season')->findAllByColumn('season');
        return [$current, ...$past];
    }

    /** Remove all of a player's runs for one game. */
    public function remove(string $game, int $userId): int
    {
        return $this->deleteForRemoval($game, $userId);
    }

    /** Reset every mode and list in the game's current ruleset. */
    public function resetSeason(string $game): int
    {
        return $this->deleteForRemoval($game, null);
    }

    public function countForRemoval(string $game, ?int $userId): int
    {
        $scope = $this->removalScope($game, $userId);
        if ($scope === null) {
            return 0;
        }
        [$where, $params] = $scope;
        return (int) $this->select('SELECT COUNT(*) FROM '.ScoreModel::TABLE.' WHERE '.$where, $params)->fetchColumn();
    }

    private function deleteForRemoval(string $game, ?int $userId): int
    {
        $scope = $this->removalScope($game, $userId);
        if ($scope === null) {
            return 0;
        }
        [$where, $params] = $scope;
        return $this->db->execute('DELETE FROM '.ScoreModel::TABLE.' WHERE '.$where, $params)->rowCount();
    }

    /** @return array{string, list<string|int>}|null */
    private function removalScope(string $game, ?int $userId): ?array
    {
        if ($userId !== null) {
            return ['game_slug = ? AND user_id = ?', [$game, $userId]];
        }

        $scoring = $this->scoring($game);
        if ($scoring === []) {
            return null;
        }
        return ['game_slug = ? AND season = ?', [$game, $scoring['ruleset'] ?? '1']];
    }

    public function rankOf(string $game, int $userId, string $mode, string $season, string $list): int
    {
        $manifest = ['slug' => $game, 'scoring' => $this->scoring($game)];
        return $this->rankedResult($manifest, $userId, $mode, $season, $list)['rank'];
    }

    /** Internal result for a submitted run, using the same rankings as top(). */
    public function rankedResult(array $manifest, int $userId, string $mode, string $season, string $list): array
    {
        $scoring = $manifest['scoring'] ?? [];
        $order = $scoring['order'] ?? 'high';
        $current = $season === ($scoring['ruleset'] ?? '1');
        $params = [$manifest['slug'], $mode, $season, $list];
        $sql = $this->bestsSql($order, $current, self::BOARD_FILTERS);
        $board = $this->select($sql, [...$params, ...$params])->fetchAll(PDO::FETCH_ASSOC);
        $this->sortBests($board, $order);

        $boardKey = ['list' => $list, 'season' => $season];
        foreach ($board as $index => $row) {
            if ((int) $row['user_id'] === $userId) {
                return ['rank' => $index + 1, 'best' => (int) $row['best']] + $boardKey;
            }
        }
        return ['rank' => 0, 'best' => null] + $boardKey;
    }

    /** Find each player's best and when they reached it, applying identical filters to both passes. */
    private function bestsSql(string $order, bool $current, string $filters): string
    {
        $agg = $order === 'low' ? 'MIN' : 'MAX';
        $table = ScoreModel::TABLE;
        return "SELECT s.user_id, b.best, MIN(s.created_at) AS first_at
            FROM $table s
            JOIN (SELECT user_id, $agg(score) AS best FROM $table WHERE $filters GROUP BY user_id) b
                ON b.user_id = s.user_id AND b.best = s.score
            JOIN users u ON u.id = s.user_id
            WHERE $filters".($current ? ' AND u.is_active = TRUE' : '').'
            GROUP BY s.user_id, b.best';
    }

    private function sortBests(array &$board, string $order): void
    {
        $direction = $order === 'low' ? 1 : -1;
        usort($board, fn ($a, $b) => [$direction * ((int) $a['best'] <=> (int) $b['best']), (int) $a['first_at'], (int) $a['user_id']]
            <=> [0, (int) $b['first_at'], (int) $b['user_id']]);
    }

    private function scoring(string $game): array
    {
        return isset($this->container['gameRegistry']) ? ($this->container['gameRegistry']->get($game)['scoring'] ?? []) : [];
    }

    private function select(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
}
