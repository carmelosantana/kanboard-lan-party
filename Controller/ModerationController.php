<?php
namespace Kanboard\Plugin\LanParty\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\LanParty\Model\EventModel;
use Kanboard\Plugin\LanParty\Model\ManifestValidator;
use Kanboard\Plugin\LanParty\Model\ScoreModel;

// Settings → LAN Party (admins only, ACL in Plugin.php and checked again here).
// Admins can remove a player's scores across seasons, reset the current season, or manage events.
class ModerationController extends BaseController
{
    public function index(): void
    {
        $this->requireAdmin();
        $this->renderIndex();
    }

    private function renderIndex(?array $selection = null): void
    {
        $scores = new ScoreModel($this->container);
        $games = [];
        foreach ($this->gameRegistry->all() as $slug => $game) {
            if (isset($game['scoring'])) {
                $games[$slug] = $game['title'];
            }
        }
        $events = new EventModel($this->container);
        $eventId = $this->eventId($this->request->getStringParam('event_id'));
        $this->response->html($this->helper->layout->config('LanParty:config/moderation', [
            'title' => t('Settings').' &gt; '.t('LAN Party'),
            'games' => $games,
            'players' => $scores->players(),
            'selection' => $selection,
            'events' => $events->all(EventModel::ADMIN_LIST_LIMIT),
            'editEvent' => $eventId === false ? null : $events->find($eventId),
            'eventTimezone' => new DateTimeZone($this->timezoneModel->getCurrentTimezone()),
            'now' => time(),
        ]));
    }

    public function confirmRemove(): void
    {
        $this->requireAdmin();
        $target = $this->removalTarget(
            $this->request->getStringParam('game_slug'),
            $this->request->getStringParam('user_id')
        );
        $game = $target === null ? null : $this->gameRegistry->get($target[0]);
        $players = (new ScoreModel($this->container))->players();
        if (empty($game['scoring']) || ($target[1] !== null && ! isset($players[$target[1]]))) {
            $this->flash->failure(t('Choose a scoring game and a player or season reset.'));
            $this->redirectToIndex();
            return;
        }

        [$slug, $userId] = $target;
        $params = ['plugin' => 'LanParty', 'game_slug' => $slug, 'user_id' => $userId ?? ''];
        if ($this->request->getStringParam('select_target') === '1') {
            $this->renderIndex($params);
            return;
        }

        $scores = $this->db->table(ScoreModel::TABLE)->eq('game_slug', $slug);
        if ($userId === null) {
            $scores->eq('season', $game['scoring']['ruleset'] ?? '1');
        } else {
            $scores->eq('user_id', $userId);
        }
        $data = [
            'title' => t('Remove scores'),
            'gameTitle' => $game['title'],
            'playerName' => $userId === null ? t('everyone') : $players[$userId],
            'count' => $scores->count(),
            'reset' => $userId === null,
            'target' => $params,
        ];
        $this->response->html($this->request->isAjax()
            ? $this->template->render('LanParty:config/remove_confirm', $data)
            : $this->helper->layout->config('LanParty:config/remove_confirm', $data));
    }

    public function remove(): void
    {
        $this->requireAdmin();
        if (! $this->request->isPost()) {
            $this->redirectToIndex();
            return;
        }
        $this->checkCSRFForm();
        $target = $this->removalTarget($this->request->getRawValue('game_slug'), $this->request->getRawValue('user_id'));
        if ($target === null) {
            $this->flash->failure(t('Choose a scoring game and a player or season reset.'));
        } elseif ($this->request->getRawValue('confirmed') !== '1') {
            $this->flash->failure(t('Confirm the removal before deleting scores.'));
        } elseif ($target[1] === null && $this->request->getRawValue('confirmation') !== 'reset') {
            $this->flash->failure(t('Type “reset” to confirm the season reset.'));
        } else {
            $count = (new ScoreModel($this->container))->remove(...$target);
            $this->flash->success(t('%d scores removed.', $count));
        }
        $this->redirectToIndex();
    }

    /** @return array{string, ?int}|null */
    private function removalTarget(mixed $slug, mixed $player): ?array
    {
        if (! is_string($slug) || ! preg_match(ManifestValidator::SLUG_PATTERN.'D', $slug)) {
            return null;
        }
        if ($player === null || $player === '') {
            return [$slug, null];
        }
        $userId = filter_var($player, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        return $userId === false ? null : [$slug, $userId];
    }

    public function saveEvent(): void
    {
        $this->requireAdmin();
        $this->checkCSRFForm();
        $rawId = $this->request->getRawValue('event_id');
        $id = $rawId === null ? null : $this->eventId($rawId);
        $title = $this->request->getRawValue('title');
        $game = $this->request->getRawValue('game_slug');
        $timezone = new DateTimeZone($this->timezoneModel->getCurrentTimezone());
        $startsAt = $this->eventTime($this->request->getRawValue('starts_at'), $timezone);
        $endsAt = $this->eventTime($this->request->getRawValue('ends_at'), $timezone);

        $events = new EventModel($this->container);
        if ($id !== false && is_string($title) && ($game === null || is_string($game))
            && $startsAt !== null && $endsAt !== null
            && $events->save($id, $title, $startsAt, $endsAt, $game === '' ? null : $game, $this->userSession->getId())) {
            $this->flash->success(t('Event saved.'));
        } else {
            $this->flash->failure(t('Enter an event title of up to 60 characters and an end time after the start time.'));
        }
        $this->redirectToIndex($id ?: null);
    }

    public function endEvent(): void
    {
        $this->requireAdmin();
        $this->checkCSRFForm();
        $id = $this->eventId($this->request->getRawValue('event_id'));
        if ($id !== false && (new EventModel($this->container))->end($id)) {
            $this->flash->success(t('Event ended.'));
        } else {
            $this->flash->failure(t('Choose a running event.'));
        }
        $this->redirectToIndex();
    }

    private function eventId(mixed $value): int|false
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    }

    private function eventTime(mixed $value, DateTimeZone $timezone): ?int
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/D', $value)) {
            return null;
        }
        $format = strlen($value) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $local = DateTimeImmutable::createFromFormat('!'.$format, $value, $timezone);
        return $local && $local->format($format) === $value ? $local->getTimestamp() : null;
    }

    private function redirectToIndex(?int $eventId = null): void
    {
        $params = ['plugin' => 'LanParty'];
        if ($eventId !== null) {
            $params['event_id'] = $eventId;
        }
        $this->response->redirect($this->helper->url->to('ModerationController', 'index', $params));
    }

    private function requireAdmin(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
    }
}
