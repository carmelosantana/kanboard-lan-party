<?php $renderBoards = function (array $boards): void { ?>
    <?php if ($boards === []): ?>
        <?= $this->lanpartyKit->empty(t('No scored games installed'), '') ?>
    <?php endif ?>
    <?php foreach ($boards as ['game' => $game, 'rows' => $rows]): ?>
        <p>
            <?= $this->url->link($this->text->e($game['title']), 'LauncherController', 'game', ['plugin' => 'LanParty', 'slug' => $game['slug']]) ?>
            <?php if (count($game['scoring']['modes']) > 1): ?>
                <small>· <?= $this->text->e($game['scoring']['modes'][0]['label']) ?></small>
            <?php endif ?>
        </p>
        <?php if ($rows === []): ?>
            <?= $this->lanpartyKit->empty(t('No scores yet'), '') ?>
        <?php else: ?>
            <table>
                <caption><?= $this->text->e($game['scoring']['unit']) ?></caption>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td data-col="rank"><?= (int) $row['rank'] ?></td>
                        <td data-col="name"><?= $this->text->e($row['name']) ?><?php if ($row['trust'] === 'client'): ?> <?= $this->lanpartyKit->pill(t('Unverified')) ?><?php endif ?><?php if ($row['is_admin']): ?> <?= $this->lanpartyKit->pill(t('Admin')) ?><?php endif ?></td>
                        <td data-col="score"><?= (int) $row['score'] ?></td>
                    </tr>
                <?php endforeach ?>
            </table>
        <?php endif ?>
    <?php endforeach ?>
<?php }; ?>
<div class="lp-launcher">
    <section>
        <h2><?= t('Current season') ?></h2>
        <?php $renderBoards($boards); ?>
    </section>
    <?php if ($events !== []): ?>
        <section>
            <h2><?= t('Events') ?></h2>
            <?php foreach ($events as $event): ?>
                <section>
                    <h3><?= $this->text->e($event['title']) ?></h3>
                    <?php $renderBoards($event['boards']); ?>
                </section>
            <?php endforeach ?>
        </section>
    <?php endif ?>
</div>
