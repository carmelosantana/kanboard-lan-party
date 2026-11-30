<?php
namespace Kanboard\Plugin\LanParty\Model;

use Kanboard\Core\Base;

class EventModel extends Base
{
    public const TABLE = 'lanparty_events';
    public const TITLE_MAX = 60;
    public const ADMIN_LIST_LIMIT = 50;

    public function all(int $limit = self::ADMIN_LIST_LIMIT): array
    {
        return $this->db->table(self::TABLE)->desc('starts_at')->desc('id')->limit($limit)->findAll();
    }

    public function openOrRecent(int $now, int $withinSeconds, int $limit): array
    {
        // Open events end after now, so descending end times put them first.
        return $this->db->table(self::TABLE)
            ->lte('starts_at', $now)
            ->gte('ends_at', $now - $withinSeconds)
            ->desc('ends_at')
            ->desc('id')
            ->limit($limit)
            ->findAll();
    }

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    public function save(?int $id, string $title, int $startsAt, int $endsAt, ?string $game, int $userId): bool
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX || $startsAt >= $endsAt
            || ($game !== null && ! preg_match(ManifestValidator::SLUG_PATTERN.'D', $game))) {
            return false;
        }

        $values = ['title' => $title, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'game_slug' => $game];
        if ($id === null) {
            return $this->db->table(self::TABLE)->insert($values + ['created_by' => $userId, 'created_at' => time()]);
        }
        return $this->find($id) !== null && $this->db->table(self::TABLE)->eq('id', $id)->update($values);
    }

    public function end(int $id): bool
    {
        $now = time();
        // Only shorten a running window, including when two requests try to end it.
        $stmt = $this->db->getConnection()->prepare('UPDATE '.self::TABLE.'
            SET ends_at = ? WHERE id = ? AND starts_at < ? AND ends_at > ?');
        $stmt->execute([$now, $id, $now, $now]);
        return $stmt->rowCount() > 0;
    }
}
