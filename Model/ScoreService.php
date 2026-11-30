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

    /** Record one server run. The game and run reference identify its original result on retries. */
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
        $repeat = $this->recordedResult($game, $runRef);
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

        $user = $this->userModel->getById($userId);
        if (empty($user)) {
            throw new ScoreRejected('bad_request', 'Unknown user.');
        }
        $list = (($opts['bots'] ?? false) === true || $this->agentFilter->agentIds([$userId]) !== []) ? 'bots' : 'humans';
        $eligible = (int) (bool) ($opts['eligible'] ?? true);
        $isAdmin = (int) ($user['role'] === Role::APP_ADMIN);
        $name = ($user['name'] ?? '') !== '' ? $user['name'] : $user['username'];
        $finishedAt = $opts['finished_at'] ?? time();

        // PDO lets us inspect the constraint error after rolling back, including on Postgres.
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT INTO '.ScoreModel::TABLE.'
                (game_slug, user_id, score, mode, season, list, trust, eligible, is_admin, name_snapshot, run_ref, level, created_at)
                VALUES (?, ?, ?, ?, ?, ?, \'server\', ?, ?, ?, ?, ?, ?)');
            $insert->execute([$game, $userId, $score, $mode, $season, $list, $eligible, $isAdmin, $name,
                $runRef, $opts['level'] ?? null, $finishedAt]);

            $result = $this->rankedResult($pdo, $game, $userId, $mode, $season, $list, $scoring['order'] ?? 'high',
                $launchOut || $season === $ruleset);
            // Keep the submission-time rank and best alongside the supplied meta for exact replay.
            $meta = json_encode(['meta' => $opts['meta'] ?? null, 'result' => $result],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $update = $pdo->prepare('UPDATE '.ScoreModel::TABLE.' SET meta = ? WHERE game_slug = ? AND run_ref = ?');
            $update->execute([$meta, $game, $runRef]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && str_starts_with((string) $e->getCode(), '23')) {
                // A concurrent insert can win after the lookup. Require the matching row before treating a constraint error as a repeat.
                $repeat = $this->recordedResult($game, $runRef);
                if ($repeat !== null) {
                    return $repeat;
                }
            }
            throw $e;
        }

        return $result + ['list' => $list, 'season' => $season];
    }

    private function recordedResult(string $game, string $runRef): ?array
    {
        $row = $this->db->table(ScoreModel::TABLE)
            ->columns('meta', 'list', 'season')
            ->eq('game_slug', $game)
            ->eq('run_ref', $runRef)
            ->findOne();
        if (empty($row)) {
            return null;
        }
        return json_decode($row['meta'], true, flags: JSON_THROW_ON_ERROR)['result']
            + ['list' => $row['list'], 'season' => $row['season']];
    }

    private function rankedResult(
        PDO $pdo, string $game, int $userId, string $mode, string $season, string $list, string $order, bool $currentSeason
    ): array {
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

        $board = $query->fetchAll(PDO::FETCH_ASSOC);
        usort($board, fn ($a, $b) => [$direction * ((int) $a['best'] <=> (int) $b['best']), (int) $a['first_at'], (int) $a['user_id']]
            <=> [0, (int) $b['first_at'], (int) $b['user_id']]);
        foreach ($board as $index => $row) {
            if ((int) $row['user_id'] === $userId) {
                return ['rank' => $index + 1, 'best' => (int) $row['best']];
            }
        }
        return ['rank' => 0, 'best' => null];
    }
}
