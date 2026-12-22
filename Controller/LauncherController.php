<?php
namespace Kanboard\Plugin\LanParty\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\LanParty\Model\RunModel;
use Kanboard\Plugin\LanParty\Model\ScoreModel;

// GET lanparty (launcher: hero + rows of cards) and GET lanparty/game/:slug (detail page with Play).
class LauncherController extends BaseController
{
    private const WEEK = 7 * 86400;

    public function index(): void
    {
        $games = $this->gameRegistry->all();
        $scores = new ScoreModel($this->container);
        $userId = $this->userSession->getId();

        $bests = [];
        foreach ($games as $slug => $game) {
            $bests[$slug] = $this->best($scores, $game, $userId);
        }

        $originals = array_filter($games, fn ($g) => $g['kind'] === 'original');
        $rows = array_filter([
            t('Continue playing') => array_intersect_key($games, array_flip($scores->playedSlugs($userId))),
            t('LAN Party Originals') => $originals,
            t('Engine games') => array_filter($games, fn ($g) => $g['kind'] === 'engine'),
        ]);

        // The most-played listed game this week; a disabled or unregistered slug passes to the next one.
        $played = array_values(array_intersect($scores->mostPlayedSlugsSince(time() - self::WEEK), array_keys($games)));
        $hero = $games[$played[0] ?? ''] ?? reset($originals) ?: reset($games) ?: null;

        $this->render('LanParty:launcher/index', [
            'title' => t('LAN Party'),
            'hero' => $hero,
            'rows' => $rows,
            'bests' => $bests,
        ]);
    }

    public function game(): void
    {
        $game = $this->gameRegistry->get($this->request->getStringParam('slug'));
        if ($game === null) {
            throw new PageNotFoundException();
        }
        $invite = $this->request->getStringParam('invite');
        $offer = $invite !== '' && getenv('LANPARTY_ORIGIN')
            ? $this->lanpartyInbox->challenge($this->userSession->getId(),$game['slug'],$invite) : null;
        if (! empty($game['launch_out'])) {
            $launch = $game['launch'];
            $params = ['plugin'=>$launch['plugin']];
            if ($offer) {
                $params['invite'] = $invite;
                $params += array_intersect_key($offer,array_flip(['mode','level','seed','ruleset','deadline']));
            }
            $this->render('LanParty:launcher/game', [
                'title' => $game['title'],
                'game' => $game,
                'launch' => $this->helper->url->href($launch['controller'], $launch['action'], $params),
                'board' => $this->scoreBoard($game),
                'challenge' => null,
                'run' => null,
            ], loadHost: false);
            return;
        }
        $scores = new ScoreModel($this->container);
        $slug = $game['slug'];
        $endpoint = fn (string $controller, string $action, array $params = []) =>
            $this->helper->url->to($controller, $action, $params + ['plugin' => 'LanParty']);
        $challenge = $offer ? ['name'=>null,'best'=>null]+$offer : $this->challenge($scores, $game);
        $boardContext = $offer ? ['invite'=>$invite] : ($challenge === null ? [] : [
            'level' => $challenge['level'], 'seed' => $challenge['seed'], 'from' => $this->request->getIntegerParam('from'),
        ]);

        $this->render('LanParty:launcher/game', [
            'title' => $game['title'],
            'game' => $game,
            'board' => $this->scoreBoard($game, $boardContext),
            'challenge' => $challenge,
            'csrf' => $this->token->getReusableCSRFToken(),
            // A scored game's first run token; each accepted score returns the next.
            'run' => isset($game['scoring']) ? (new RunModel($this->container))->issue($this->userSession->getId(), $slug) : null,
            'player' => $this->player(),
            // Absolute on application_url when it is set. Otherwise relative: Kanboard's fallback base is a fixed
            // http://localhost/, so the host resolves the link against the page's own address instead.
            'share' => $this->helper->url->to('LauncherController', 'game', ['plugin' => 'LanParty', 'slug' => $slug], '', $this->configModel->get('application_url') !== ''),
            // url->to(), not href(): href() pre-escapes & as &amp;, and the whole JSON is escaped once in the template.
            'endpoints' => [
                'score' => $endpoint('ScoreController', 'submit'),
                'scores' => $endpoint('ScoreController', 'board', ['slug' => $slug]),
                'save' => $endpoint('SaveController', 'save'),
                'load' => $endpoint('SaveController', 'load', ['slug' => $slug]),
            ],
        ]);
    }

    private function scoreBoard(array $game, array $context = []): ?array
    {
        if (! isset($game['scoring'])) {
            return null;
        }

        $slug = $game['slug'];
        $scores = $this->lanpartyScores;
        $seasons = $scores->seasons($slug);
        $modes = array_column($game['scoring']['modes'], 'label', 'id');
        $lists = ['humans' => e('Humans'), 'bots' => e('Bots')];
        $periods = ['all' => e('All time'), 'week' => e('This week')];
        $choices = [
            'season' => $seasons,
            'mode' => array_keys($modes) ?: [''],
            'list' => array_keys($lists),
            'period' => array_keys($periods),
        ];
        $sharedBoards = $this->sharedBoards($slug);
        if ($sharedBoards !== null) {
            $choices += ['view' => ['local', 'shared'], 'board' => array_keys($sharedBoards['choices'])];
        }
        $selected = [];
        foreach ($choices as $key => $values) {
            $requested = $this->request->getStringParam($key, $values[0]);
            $selected[$key] = in_array($requested, $values, true) ? $requested : $values[0];
        }

        $tabs = [
            'mode' => ['label' => e('Mode'), 'choices' => $modes],
            'list' => ['label' => e('Score list'), 'choices' => $lists],
            'period' => ['label' => e('Period'), 'choices' => $periods],
        ];
        $shared = null;
        if ($sharedBoards !== null) {
            $copy = require __DIR__.'/../Locale/en_US/federation.php';
            $view = ['label' => $copy['scores.shared.view'], 'choices' => [
                'local' => $copy['scores.shared.this_server'], 'shared' => $copy['scores.shared.shared'],
            ]];
            if ($selected['view'] === 'shared') {
                // Shared boards hold the current ruleset and every period, so those two filters step aside.
                $tabs = ['view' => $view, 'board' => ['label' => $copy['scores.shared.board'], 'choices' => $sharedBoards['choices']]]
                    + array_diff_key($tabs, ['period' => true]);
                $query = ['game_id' => $sharedBoards['game_id'], 'ruleset' => $game['scoring']['ruleset'],
                    'mode' => $selected['mode'], 'list' => $selected['list']];
                $shared = ['copy' => $copy, 'sharing' => $sharedBoards['sharing'], 'board' => $sharedBoards['choices'][$selected['board']],
                    'theirs' => $selected['board'] !== $this->lanpartyDirectory->origin,
                    'rows' => $selected['board'] === $this->lanpartyDirectory->origin
                        ? $this->lanpartySharedBoard->top($query, 10)
                        : $this->lanpartySharedBoard->peerBoard($selected['board'], $query, 10)];
            } else {
                $tabs = ['view' => $view] + $tabs;
            }
        }
        $since = $selected['period'] === 'week' ? time() - ScoreModel::WEEK : null;
        $rows = $shared === null ? $scores->top($slug, $selected['mode'], $selected['season'], $selected['list'], 10, $since) : [];

        // A GET form replaces the action's query string, so carry any routing parameters as inputs.
        $url = $this->helper->url->to('LauncherController', 'game', ['plugin' => 'LanParty', 'slug' => $slug]);
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($query, $routeParams);
        $params = $routeParams + $selected + $context;

        return compact('seasons', 'tabs', 'selected', 'rows', 'shared', 'path', 'params');
    }

    /** The boards this game is shared with: each peer's own, then the one kept here. Null when it is not shared. */
    private function sharedBoards(string $slug): ?array
    {
        if (! isset($this->container['lanpartySharedBoard'])) {
            return null;
        }
        $copy = require __DIR__.'/../Locale/en_US/federation.php';
        foreach ($this->lanpartySharedBoard->games() as $id => $entry) {
            if ($entry['game']['slug'] === $slug) {
                $choices = [];
                foreach ($entry['peers'] as $peer) {
                    $choices[$peer] = substr($peer, strlen('https://'));
                }
                $choices[$this->lanpartyDirectory->origin] = $copy['scores.shared.this_server'];
                $options = $this->lanpartySharedBoard->options($this->userSession->getId());
                return ['game_id' => $id, 'choices' => $choices, 'sharing' => $options[$id]['enabled']];
            }
        }
        return null;
    }

    // The stylesheets and host bridge are attached here, not in Plugin::initialize(), so only launcher pages load them.
    // They come after Harbor's kit; the fallback lays out the media markup when Harbor 2.1.0's media module does not.
    private function render(string $template, array $params, bool $loadHost = true): void
    {
        $this->hook->on('template:layout:css', ['template' => 'plugins/LanParty/Assets/css/lanparty.css']);
        if (! $this->helper->lanpartyKit->harbor()) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/LanParty/Assets/css/lanparty-fallback.css']);
        }
        if ($loadHost) {
            $this->hook->on('template:layout:js', ['template' => 'plugins/LanParty/Assets/js/lanparty-host.js']);
            if (getenv('LANPARTY_ORIGIN') && isset($params['game'])) {
                $prefs = $this->lanpartyInbox->preferences($this->userSession->getId());
                if ($prefs['enabled'] && !$prefs['hidden']) {
                    $params['social'] = $this->helper->url->href('LanPartySocialController','update',['plugin'=>'LanParty']);
                    $this->hook->on('template:layout:js', ['template'=>'plugins/LanParty/Assets/js/lanparty-social.js']);
                }
            }
        }
        $this->response->html($this->helper->layout->app($template, $params));
    }

    private function best(ScoreModel $scores, array $game, int $userId): ?int
    {
        return isset($game['scoring']) ? $scores->best($game['slug'], $userId, $game['scoring']['order']) : null;
    }

    /** The signed-in player as the SDK's ready() reports it (no avatar in phase 1). */
    private function player(): array
    {
        $user = $this->userSession->getAll();
        return ['id' => (int) $user['id'], 'name' => ($user['name'] ?? '') ?: $user['username'], 'avatar_url' => null];
    }

    /**
     * The shared level and seed when both match the score regexes and `from` is set: the run starts there. Name and
     * best (the sharer's best on that level, not the shared run's score) are filled only when the `from` user has a
     * score on that level, so ?from=N only shows the name of someone who has played it; otherwise they are null and
     * the page shows no banner.
     */
    private function challenge(ScoreModel $scores, array $game): ?array
    {
        $level = $this->request->getStringParam('level');
        $seed = $this->request->getStringParam('seed');
        $from = $this->request->getIntegerParam('from');
        if ($level === '' || $seed === '' || $from <= 0
            || ! preg_match(ScoreModel::LEVEL_RE, $level) || ! preg_match(ScoreModel::SEED_RE, $seed)) {
            return null;
        }
        $challenge = ['name' => null, 'best' => null, 'level' => $level, 'seed' => $seed];
        $best = isset($game['scoring']) ? $scores->best($game['slug'], $from, $game['scoring']['order'], $level) : null;
        $user = $best === null ? null : $this->userModel->getById($from);
        if (! empty($user)) {
            $challenge['name'] = $user['name'] ?: $user['username'];
            $challenge['best'] = $best;
        }
        return $challenge;
    }
}
