<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\LanParty\Model\EventModel;

class ScoresController extends BaseController
{
    private const LIMIT = 5;
    private const RECENT = 14 * 86400;

    public function index(): void
    {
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
        $now = time();
        foreach ((new EventModel($this->container))->all() as $event) {
            if ($event['starts_at'] > $now || $event['ends_at'] < $now - self::RECENT) {
                continue;
            }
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

        $this->render('LanParty:launcher/scores', ['title' => t('Scores'), 'boards' => $boards, 'events' => $events]);
    }

    private function render(string $template, array $params): void
    {
        $this->hook->on('template:layout:css', ['template' => 'plugins/LanParty/Assets/css/lanparty.css']);
        $this->response->html($this->helper->layout->app($template, $params));
    }
}
