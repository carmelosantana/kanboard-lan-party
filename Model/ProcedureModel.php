<?php
namespace Kanboard\Plugin\LanParty\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

final class ProcedureModel extends Base
{
    public function games(): array
    {
        $this->requireUser();

        $games = [];
        foreach ($this->gameRegistry->all() as $game) {
            $scoring = $game['scoring'] ?? null;
            $games[] = [
                'slug' => $game['slug'],
                'title' => $game['title'],
                'tagline' => $game['tagline'] ?? '',
                'version' => $game['version'],
                'kind' => $game['kind'],
                'players' => ['min' => $game['players']['min'], 'max' => $game['players']['max']],
                'modes' => $game['modes'],
                'scoring' => $scoring === null ? null : [
                    'order' => $scoring['order'],
                    'unit' => $scoring['unit'],
                    'ruleset' => $scoring['ruleset'],
                    'modes' => array_map(static fn (array $mode): array => [
                        'id' => $mode['id'],
                        'label' => $mode['label'],
                    ], $scoring['modes']),
                ],
            ];
        }
        return $games;
    }

    public function saveForCaller(mixed $slug): ?array
    {
        $userId = $this->requireUser();
        if ($this->enabledGame($slug) === null) {
            return null;
        }

        $row = (new SaveModel($this->container))->loadRow($userId, $slug);
        return $row === null ? null : [
            'slug' => $slug,
            'updated_at' => (int) $row['updated_at'],
            'data' => $row['data'],
        ];
    }

    public function scores(mixed $slug, mixed $mode, mixed $list, mixed $limit): ?array
    {
        $this->requireUser();
        if (! is_string($mode) || ! in_array($list, ['humans', 'bots'], true)) {
            return null;
        }
        $scoring = $this->enabledGame($slug)['scoring'] ?? null;
        if ($scoring === null) {
            return null;
        }

        $modes = array_column($scoring['modes'], 'id') ?: [''];
        if ($mode === '') {
            $mode = $modes[0];
        }
        if (! in_array($mode, $modes, true)) {
            return null;
        }

        $limit = is_int($limit) || (is_string($limit) && ctype_digit($limit))
            ? max(1, min(100, (int) $limit))
            : 10;
        $rows = $this->lanpartyScores->top($slug, $mode, $scoring['ruleset'], $list, $limit, scoring: $scoring);
        return array_map(static fn (array $row): array => [
            'rank' => $row['rank'],
            'user_id' => $row['user_id'],
            'name' => $row['name'],
            'score' => $row['score'],
            'level' => $row['level'],
            'date' => $row['date'],
        ], $rows);
    }

    private function enabledGame(mixed $slug): ?array
    {
        if (! is_string($slug) || ! preg_match(ManifestValidator::SLUG_PATTERN.'D', $slug)) {
            return null;
        }
        return $this->gameRegistry->get($slug);
    }

    private function requireUser(): int
    {
        $userId = (int) $this->userSession->getId();
        if ($userId <= 0 || (isset($this->container['api']) && $this->api->getUsername() === 'jsonrpc')) {
            throw new AccessDeniedException();
        }
        return $userId;
    }
}
