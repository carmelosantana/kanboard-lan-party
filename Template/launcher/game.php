<div class="lp-launcher lp-game">
    <section class="lp-hero">
        <img class="lp-hero-art" src="<?= $this->text->e($this->url->dir().$game['base_url'].($game['art']['hero'] ?? $game['art']['cover'])) ?>" alt="">
        <div class="lp-hero-body">
            <?php if ($challenge !== null && $challenge['best'] !== null): ?>
                <p class="lp-challenge">
                    <?= t('Beat %s’s best: %s', $challenge['name'], $challenge['best']) ?>
                    <span class="lp-challenge-meta"><?= t('Level') ?> <?= $this->text->e($challenge['level']) ?> · <?= t('Seed') ?> <?= $this->text->e($challenge['seed']) ?></span>
                </p>
            <?php endif ?>
            <h1 class="lp-hero-title"><?= $this->text->e($game['title']) ?></h1>
            <?php if (! empty($game['tagline'])): ?>
                <p class="lp-tagline"><?= $this->text->e($game['tagline']) ?></p>
            <?php endif ?>
            <?php if (isset($launch)): ?>
                <a class="lp-button lp-play" href="<?= $launch ?>"><?= t('Play') ?></a>
                <p class="lp-muted"><?= t('Opens its own page') ?></p>
            <?php else: ?>
                <button type="button" class="lp-button lp-play"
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
            <p class="lp-licences">
                <?= t('Code licence') ?>: <?= $this->text->e($game['licence']) ?> ·
                <?= t('Content licence') ?>: <?= $this->text->e($game['content_licence']) ?>
            </p>
        </div>
    </section>
    <?php if ($board !== null): ?>
        <section class="lp-boards">
            <h2 class="lp-row-title"><?= t('Leaderboard') ?></h2>
            <div class="lp-board-controls">
                <form class="lp-board-season" method="get" action="<?= $this->text->e($board['path']) ?>">
                    <?php foreach (array_diff_key($board['params'], ['season' => true]) as $name => $value): ?>
                        <input type="hidden" name="<?= $this->text->e($name) ?>" value="<?= $this->text->e($value) ?>">
                    <?php endforeach ?>
                    <label for="lp-board-season"><?= t('Season') ?></label>
                    <select name="season" id="lp-board-season">
                        <?php foreach ($board['seasons'] as $season): ?>
                            <option value="<?= $this->text->e($season) ?>"<?= $season === $board['selected']['season'] ? ' selected' : '' ?>><?= $season === '' ? t('Unnamed season') : $this->text->e($season) ?></option>
                        <?php endforeach ?>
                    </select>
                    <button type="submit"><?= t('Apply') ?></button>
                </form>
                <?php foreach ($board['tabs'] as $key => $tab): ?>
                    <?php if (count($tab['choices']) > 1): ?>
                        <nav class="lp-board-tabs" aria-label="<?= $this->text->e($tab['label']) ?>">
                            <?php foreach ($tab['choices'] as $value => $label): ?>
                                <?php $query = http_build_query(array_replace($board['params'], [$key => $value])); ?>
                                <a href="<?= $this->text->e($board['path'].'?'.$query) ?>"<?= $value === $board['selected'][$key] ? ' aria-current="page"' : '' ?>><?= $this->text->e($label) ?></a>
                            <?php endforeach ?>
                        </nav>
                    <?php endif ?>
                <?php endforeach ?>
            </div>
            <?php if ($board['rows'] === []): ?>
                <p class="lp-muted"><?= t('No scores yet') ?></p>
            <?php else: ?>
                <table class="lp-board-table">
                    <?php foreach ($board['rows'] as $row): ?>
                        <tr>
                            <td class="lp-board-rank"><?= (int) $row['rank'] ?></td>
                            <td class="lp-board-name">
                                <?= $this->text->e($row['name']) ?>
                                <?php if ($row['trust'] === 'client'): ?><span class="lp-badge"><?= t('Unverified') ?></span><?php endif ?>
                                <?php if ($row['is_admin']): ?><span class="lp-badge"><?= t('Admin') ?></span><?php endif ?>
                            </td>
                            <td class="lp-board-score"><?= (int) $row['score'] ?></td>
                        </tr>
                    <?php endforeach ?>
                </table>
            <?php endif ?>
        </section>
    <?php endif ?>
</div>
