<div class="lp-launcher">
    <div data-slot="stage" data-kind="hero">
        <img data-slot="media-hero-art" src="<?= $this->text->e($this->url->dir().$game['base_url'].($game['art']['hero'] ?? $game['art']['cover'])) ?>" alt="">
        <div data-slot="media-hero-body">
            <?php if ($challenge !== null && $challenge['best'] !== null): ?>
                <?= $this->lanpartyKit->callout(e('Beat %s’s best: %s', $challenge['name'], $challenge['best']), e('Level %s · Seed %s', $challenge['level'], $challenge['seed']), 'info') ?>
            <?php endif ?>
            <h2><?= $this->text->e($game['title']) ?></h2>
            <?php if (! empty($game['tagline'])): ?>
                <p><?= $this->text->e($game['tagline']) ?></p>
            <?php endif ?>
            <?php if (isset($launch)): ?>
                <a class="btn btn-blue lp-play" href="<?= $launch ?>"><?= t('Play') ?></a>
                <p><small><?= t('Opens its own page') ?></small></p>
            <?php else: ?>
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
    <?php foreach ($board as $label => $rows): ?>
        <section>
            <h3><?= $this->text->e($label) ?></h3>
            <?php if ($rows === []): ?>
                <?= $this->lanpartyKit->empty(t('No scores yet'), '') ?>
            <?php else: ?>
                <table>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td data-col="rank"><?= (int) $row['rank'] ?></td>
                            <td data-col="name"><?= $this->text->e($row['name']) ?></td>
                            <td data-col="score"><?= (int) $row['score'] ?></td>
                        </tr>
                    <?php endforeach ?>
                </table>
            <?php endif ?>
        </section>
    <?php endforeach ?>
</div>
