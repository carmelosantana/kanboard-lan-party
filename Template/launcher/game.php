<div class="lp-launcher">
    <div data-slot="stage" data-kind="hero">
        <img data-slot="media-hero-art" src="<?= $this->text->e($this->url->dir().$game['base_url'].($game['art']['hero'] ?? $game['art']['cover'])) ?>" alt="">
        <div data-slot="media-hero-body">
            <?php if ($challenge !== null && $challenge['best'] !== null): ?>
                <?= $this->lanpartyKit->callout(e('Beat %s’s best: %s', $challenge['name'], $this->lanpartyKit->score($game['scoring'], (int) $challenge['best'])), e('Level %s · Seed %s', $challenge['level'], $challenge['seed']), 'info') ?>
            <?php endif ?>
            <h2><?= $this->text->e($game['title']) ?></h2>
            <?php if (! empty($game['tagline'])): ?>
                <p><?= $this->text->e($game['tagline']) ?></p>
            <?php endif ?>
            <?php if (getenv('LANPARTY_ORIGIN')): ?>
                <?php $copy = require __DIR__.'/../../Locale/en_US/federation.php' ?>
                <?= $this->url->link($copy['social.friends.heading'],'LanPartySocialController','index',['plugin'=>'LanParty'],false,'btn') ?>
                <?= $this->url->link($copy['rooms.heading'],'LanPartyRoomController','index',['plugin'=>'LanParty','slug'=>$game['slug']],false,'btn') ?>
                <?= $this->url->link($copy['saves.heading'],
                    'LanPartySyncController','index',['plugin'=>'LanParty','slug'=>$game['slug']],false,'btn') ?>
            <?php endif ?>
            <?php if (isset($launch)): ?>
                <a class="btn btn-blue lp-play" href="<?= $launch ?>"><?= t('Play') ?></a>
                <p><small><?= t('Opens its own page') ?></small></p>
            <?php else: ?>
                <?php if (isset($social)): ?>
                    <span hidden data-lp-social="<?= $social ?>" data-slug="<?= $this->text->e($game['slug']) ?>" data-csrf="<?= $this->text->e($csrf) ?>"></span>
                <?php endif ?>
                <button type="button" class="btn btn-blue lp-play"
                    data-lp-slug="<?= $this->text->e($game['slug']) ?>"
                    data-lp-src="<?= $this->text->e($this->url->dir().$game['base_url'].$game['entry']) ?>"
                    data-lp-csrf="<?= $this->text->e($csrf) ?>"
                    <?php if ($run !== null): ?>data-lp-run="<?= $this->text->e($run) ?>"<?php endif ?>
                    data-lp-endpoints="<?= $this->text->e(json_encode($endpoints, JSON_UNESCAPED_SLASHES)) ?>"
                    data-lp-base="<?= $this->text->e($this->url->dir().$game['base_url']) ?>"
                    data-lp-game="<?= $this->text->e(json_encode(['slug' => $game['slug'], 'title' => $game['title'], 'version' => $game['version']], JSON_UNESCAPED_SLASHES)) ?>"
                    data-lp-player="<?= $this->text->e(json_encode($player, JSON_UNESCAPED_SLASHES)) ?>"
                    data-lp-share="<?= $this->text->e($share) ?>"
                    <?php if ($challenge !== null): ?>data-lp-level="<?= $this->text->e($challenge['level']) ?>" data-lp-seed="<?= $this->text->e($challenge['seed']) ?>"<?php endif ?>><?= t('Play') ?></button>
            <?php endif ?>
            <p><small><?= t('Code licence') ?>: <?= $this->text->e($game['licence']) ?> · <?= t('Content licence') ?>: <?= $this->text->e($game['content_licence']) ?></small></p>
        </div>
    </div>
    <?php if ($board !== null): ?>
        <section>
            <h3><?= t('Leaderboard') ?></h3>
            <?php $shared = $board['shared'] ?>
            <?php if ($shared === null): ?>
            <form method="get" action="<?= $this->text->e($board['path']) ?>">
                <?php foreach (array_diff_key($board['params'], ['season' => true]) as $name => $value): ?>
                    <input type="hidden" name="<?= $this->text->e($name) ?>" value="<?= $this->text->e($value) ?>">
                <?php endforeach ?>
                <label for="lp-board-season"><?= t('Season') ?></label>
                <select name="season" id="lp-board-season" data-slot="control">
                    <?php foreach ($board['seasons'] as $season): ?>
                        <option value="<?= $this->text->e($season) ?>"<?= $season === $board['selected']['season'] ? ' selected' : '' ?>><?= $season === '' ? t('Unnamed season') : $this->text->e($season) ?></option>
                    <?php endforeach ?>
                </select>
                <div class="form-actions">
                    <button type="submit" class="btn btn-blue"><?= t('Apply') ?></button>
                </div>
            </form>
            <?php endif ?>
            <?php
            $filterParams = $board['params'];
            if ($board['selected']['mode'] === '') {
                unset($filterParams['mode']);
            }
            ?>
            <div data-slot="toolbar">
                <div data-slot="toolbar-filters">
                    <?php foreach (['view' => $board['tabs']['view']['label'] ?? '', 'board' => $board['tabs']['board']['label'] ?? '', 'mode' => t('Leaderboard mode'), 'list' => t('List'), 'period' => t('Period')] as $key => $name): ?>
                        <?php
                        $choices = $board['tabs'][$key]['choices'] ?? [];
                        if (count($choices) <= 1) {
                            continue;
                        }
                        ?>
                        <nav data-slot="segmented" aria-label="<?= $this->text->e($name) ?>">
                            <?php foreach ($choices as $value => $label): ?>
                                <?php $query = http_build_query(array_replace($filterParams, [$key => $value])); ?>
                                <a href="<?= $this->text->e($board['path'].'?'.$query) ?>"<?= $value === $board['selected'][$key] ? ' aria-current="page"' : '' ?>><?= $this->text->e($label) ?></a>
                            <?php endforeach ?>
                        </nav>
                    <?php endforeach ?>
                </div>
            </div>
            <?php if ($shared !== null): ?>
                <?php if (! $shared['sharing']): ?>
                    <p><?= $this->text->e($shared['copy']['scores.shared.not_sharing']) ?>
                        <?= $this->url->link($this->text->e($shared['copy']['scores.shared.start']), 'LanPartyIdentityController', 'index', ['plugin' => 'LanParty']) ?></p>
                <?php endif ?>
                <?php if ($shared['theirs'] && $shared['rows']): ?>
                    <p><?= $this->text->e(sprintf($shared['copy']['scores.shared.theirs'], $shared['board'])) ?></p>
                <?php endif ?>
                <?php $verified = $shared['theirs'] ? sprintf($shared['copy']['scores.shared.badge.verified_by'], $shared['board']) : $shared['copy']['scores.shared.badge.verified'] ?>
                <?php if ($shared['rows'] === null): ?>
                    <p role="status"><?= $this->text->e(sprintf($shared['copy']['scores.shared.offline'], $shared['board'])) ?></p>
                <?php elseif ($shared['rows'] === []): ?>
                    <?= $this->lanpartyKit->empty(t('No scores yet'), '') ?>
                <?php else: ?>
                    <table>
                        <?php foreach ($shared['rows'] as $row): ?>
                            <tr>
                                <td data-col="rank"><?= (int) $row['rank'] ?></td>
                                <td data-col="name"><?= $this->text->e($row['name']) ?><br>
                                    <?= $this->lanpartyKit->pill($row['verified'] ? $verified : $shared['copy']['scores.shared.badge.server_reported']) ?> <small><?= $this->text->e(sprintf($shared['copy']['scores.shared.reported_by'], $row['origin'])) ?></small></td>
                                <td data-col="score"><?= $this->text->e($this->lanpartyKit->score($game['scoring'], (int) $row['score'])) ?></td>
                            </tr>
                        <?php endforeach ?>
                    </table>
                <?php endif ?>
            <?php elseif ($board['rows'] === []): ?>
                <?= $this->lanpartyKit->empty(t('No scores yet'), '') ?>
            <?php else: ?>
                <table>
                    <?php foreach ($board['rows'] as $row): ?>
                        <tr>
                            <td data-col="rank"><?= (int) $row['rank'] ?></td>
                            <td data-col="name"><?= $this->text->e($row['name']) ?><?php if ($row['trust'] === 'client'): ?> <?= $this->lanpartyKit->pill(t('Unverified')) ?><?php endif ?><?php if ($row['is_admin']): ?> <?= $this->lanpartyKit->pill(t('Admin')) ?><?php endif ?></td>
                            <td data-col="score"><?= $this->text->e($this->lanpartyKit->score($game['scoring'], (int) $row['score'])) ?></td>
                        </tr>
                    <?php endforeach ?>
                </table>
            <?php endif ?>
        </section>
    <?php endif ?>
</div>
