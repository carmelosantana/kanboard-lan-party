<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\LanParty\Model\EventModel;

class ScoresController extends BaseController
{
    private const LIMIT = 5;
    private const RECENT = 14 * 86400;
    private const EVENT_LIMIT = 10;

    public function index(): void
    {
        $copy = require __DIR__.'/../Locale/en_US/federation.php';
        $games = isset($this->container['lanpartySharedBoard']) ? $this->lanpartySharedBoard->games() : [];
        if ($this->request->isPost()) {
            $this->checkReusableCSRFParam();
            $id = $this->request->getRawValue('run_id');
            if (!$games || !$this->userSession->getId() || $this->request->getRawValue('command') !== 'score.abuse'
                || !is_string($id) || !preg_match('/^[a-f0-9]{64}$/D', $id)) {
                throw new AccessForbiddenException();
            }
            $this->lanpartySharedBoard->reportAbuse($id, $this->userSession->getId());
        }
        if ($games && ($this->request->isPost() || $this->request->getIntegerParam('shared') === 1)) {
            $this->render('LanParty:launcher/scores', [
                'title'=>$copy['scores.shared.heading'], 'copy'=>$copy,
                'shared'=>$this->lanpartySharedBoard->standings(), 'csrf'=>$this->token->getReusableCSRFToken(),
            ]);
            return;
        }
        $scores = $this->lanpartyScores;
        $boards = [];
        foreach ($this->gameRegistry->all() as $slug => $game) {
            if (! isset($game['scoring'])) {
                continue;
            }
            $scoring = $game['scoring'];
            // Use the same default mode as the game page.
            $mode = $scoring['modes'][0]['id'] ?? '';
            $rows = $scores->top($slug, $mode, $scoring['ruleset'], 'humans', self::LIMIT);
            $boards[$slug] = compact('game', 'mode', 'rows');
        }

        $events = [];
        $eventModel = new EventModel($this->container);
        foreach ($eventModel->openOrRecent(time(), self::RECENT, self::EVENT_LIMIT) as $event) {
            $slug = $event['game_slug'];
            if ($slug !== null && ! isset($boards[$slug])) {
                continue;
            }

            // Scores from different games can have different units and sort orders.
            $eventBoards = [];
            $gamesInEvent = $slug === null ? $boards : [$slug => $boards[$slug]];
            foreach ($gamesInEvent as $gameSlug => $board) {
                $board['rows'] = $scores->eventTop($event, $gameSlug, $board['mode'], 'humans', self::LIMIT);
                $eventBoards[] = $board;
            }
            $events[] = ['title' => $event['title'], 'boards' => $eventBoards];
        }

        $this->render('LanParty:launcher/scores', ['title' => t('Scores'), 'boards' => $boards, 'events' => $events,
            'sharedTitle'=>$games ? $copy['scores.shared.heading'] : null]);
    }

    private function render(string $template, array $params): void
    {
        $this->hook->on('template:layout:css', ['template' => 'plugins/LanParty/Assets/css/lanparty.css']);
        $this->response->html($this->helper->layout->app($template, $params));
    }
}
