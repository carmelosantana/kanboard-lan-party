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
            'events' => $events->all(EventModel::ADMIN_LIST_LIMIT),
            'editEvent' => $eventId === false ? null : $events->find($eventId),
            'eventTimezone' => new DateTimeZone($this->timezoneModel->getCurrentTimezone()),
            'now' => time(),
        ]));
    }

    public function remove(): void
    {
        $this->requireAdmin();
        $this->checkCSRFForm();
        $slug = $this->request->getRawValue('game_slug');
        $user = $this->request->getRawValue('user_id');
        $userId = is_string($user) && ctype_digit($user) ? (int) $user : null;
        if (! is_string($slug) || ! preg_match(ManifestValidator::SLUG_PATTERN, $slug)
            || ($user !== null && $user !== '' && $userId === null)) {
            $this->flash->failure(t('Choose a game.'));
        } elseif ($this->request->getRawValue('confirm') !== '1') {
            $this->flash->failure(t('Tick the box to confirm the removal.'));
        } else {
            $count = (new ScoreModel($this->container))->remove($slug, $userId);
            $this->flash->success(t('%d scores removed.', $count));
        }
        $this->redirectToIndex();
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
