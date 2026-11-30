<?php $renderBoards = function (array $boards): void { ?>
    <?php if ($boards === []): ?>
        <p class="lp-muted"><?= t('No scored games installed') ?></p>
    <?php endif ?>
    <?php foreach ($boards as ['game' => $game, 'rows' => $rows]): ?>
        <p>
            <?= $this->url->link($this->text->e($game['title']), 'LauncherController', 'game', ['plugin' => 'LanParty', 'slug' => $game['slug']]) ?>
            <?php if (count($game['scoring']['modes']) > 1): ?>
                <span class="lp-muted">· <?= $this->text->e($game['scoring']['modes'][0]['label']) ?></span>
            <?php endif ?>
        </p>
        <?php if ($rows === []): ?>
            <p class="lp-muted"><?= t('No scores yet') ?></p>
        <?php else: ?>
            <table class="lp-board-table">
                <caption><?= $this->text->e($game['scoring']['unit']) ?></caption>
                <?php foreach ($rows as $row): ?>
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
    <?php endforeach ?>
<?php }; ?>
<div class="lp-launcher">
    <section class="lp-boards">
        <h2 class="lp-row-title"><?= t('Current season') ?></h2>
        <?php $renderBoards($boards); ?>
    </section>
    <?php if ($events !== []): ?>
        <section class="lp-boards">
            <h2 class="lp-row-title"><?= t('Events') ?></h2>
            <?php foreach ($events as $event): ?>
                <section>
                    <h3><?= $this->text->e($event['title']) ?></h3>
                    <?php $renderBoards($event['boards']); ?>
                </section>
            <?php endforeach ?>
        </section>
    <?php endif ?>
</div>
