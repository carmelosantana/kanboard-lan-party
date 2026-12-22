<?php $renderBoards = function (array $boards): void { ?>
    <?php if ($boards === []): ?>
        <?= $this->lanpartyKit->empty(t('No scored games installed'), '') ?>
    <?php endif ?>
    <?php foreach ($boards as ['game' => $game, 'rows' => $rows]): ?>
        <h3>
            <?= $this->url->link($this->text->e($game['title']), 'LauncherController', 'game', ['plugin' => 'LanParty', 'slug' => $game['slug']]) ?>
            <?php if (count($game['scoring']['modes']) > 1): ?>
                <small>· <?= $this->text->e($game['scoring']['modes'][0]['label']) ?></small>
            <?php endif ?>
        </h3>
        <?php if ($rows === []): ?>
            <?php // One quiet line per empty board: a full empty state under every game buried the boards that have scores. ?>
            <p class="form-help margin-bottom"><?= t('No scores yet') ?></p>
        <?php else: ?>
            <table>
                <?php if (! isset($game['scoring']['display'])): ?><caption><?= $this->text->e($game['scoring']['unit']) ?></caption><?php endif ?>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td data-col="rank"><?= (int) $row['rank'] ?></td>
                        <td data-col="name"><?= $this->text->e($row['name']) ?><?php if ($row['trust'] === 'client'): ?> <?= $this->lanpartyKit->pill(t('Unverified')) ?><?php endif ?><?php if ($row['is_admin']): ?> <?= $this->lanpartyKit->pill(t('Admin')) ?><?php endif ?></td>
                        <td data-col="score"><?= $this->text->e($this->lanpartyKit->score($game['scoring'], (int) $row['score'])) ?></td>
                    </tr>
                <?php endforeach ?>
            </table>
        <?php endif ?>
    <?php endforeach ?>
<?php }; ?>
<div class="lp-launcher">
    <nav class="margin-bottom">
        <?= $this->url->icon('arrow-left', t('LAN Party'), 'LauncherController', 'index', ['plugin' => 'LanParty'], false, 'btn') ?>
        <?php if (isset($shared)): ?>
            <?= $this->url->link(t('Scores'), 'ScoresController', 'index', ['plugin'=>'LanParty'], false, 'btn') ?>
            <?= $this->url->link($copy['identity.heading'], 'LanPartyIdentityController', 'index', ['plugin'=>'LanParty'], false, 'btn') ?>
        <?php elseif (isset($sharedTitle)): ?>
            <?= $this->url->link($sharedTitle, 'ScoresController', 'index', ['plugin'=>'LanParty','shared'=>1], false, 'btn') ?>
        <?php endif ?>
    </nav>
    <?php if (isset($shared)): ?>
        <?php $escape = fn ($value) => $this->text->e($value); ?>
        <h2><?= $escape($copy['scores.shared.heading']) ?></h2>
        <p><?= $escape($copy['scores.shared.intro']) ?> <?= $escape($copy['scores.shared.browser_local_note']) ?></p>
        <?php foreach ($shared as $board): ?>
            <h3><?= $escape($board['title']) ?> · <?= $board['list'] === 'bots' ? t('Bots') : t('Humans') ?>
                <?= $escape($board['label']) ?> · <?= $escape($board['ruleset']) ?></h3>
            <small><?= $escape($board['game_id']) ?></small>
            <?php if (!$board['rows']): ?>
                <p><?= t('No scores yet') ?></p>
            <?php else: ?>
                <table>
                    <?php if (! isset($board['scoring']['display'])): ?><caption><?= $escape($board['unit']) ?></caption><?php endif ?>
                    <?php foreach ($board['rows'] as $row): ?>
                        <tr>
                            <td><?= $row['rank'] ?></td>
                            <td><?= $escape($row['name']) ?></td>
                            <td><?= $escape($this->lanpartyKit->score($board['scoring'], (int) $row['score'])) ?></td>
                            <td><?= $escape(sprintf($copy['scores.shared.reported_by'], $row['origin'])) ?></td>
                            <td><?= $escape($copy[$row['verified'] ? 'scores.shared.badge.verified' : 'scores.shared.badge.server_reported']) ?></td>
                            <td>
                                <form method="post" action="<?= $this->url->href('ScoresController', 'index', ['plugin'=>'LanParty']) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                                    <input type="hidden" name="run_id" value="<?= $escape($row['id']) ?>">
                                    <button class="btn" name="command" value="score.abuse"><?= $escape($copy['scores.moderation.report_abuse']) ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </table>
            <?php endif ?>
        <?php endforeach ?>
    <?php else: ?>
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
    <?php endif ?>
</div>
