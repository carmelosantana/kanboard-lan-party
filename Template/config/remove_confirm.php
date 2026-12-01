<div class="page-header"><h2><?= t('Remove scores') ?></h2></div>
<div class="confirm">
    <p>
        <?php if ($reset): ?>
            <?= t('Remove %d scores for %s in %s this season?', $count, $this->text->e($playerName), $this->text->e($gameTitle)) ?>
        <?php else: ?>
            <?= t('Remove %d scores for %s in %s across all seasons?', $count, $this->text->e($playerName), $this->text->e($gameTitle)) ?>
        <?php endif ?>
        <?= t('This cannot be undone.') ?>
    </p>
    <form method="post" action="<?= $this->url->href('ModerationController', 'remove', ['plugin' => 'LanParty']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="game_slug" value="<?= $this->text->e($target['game_slug']) ?>">
        <input type="hidden" name="user_id" value="<?= $this->text->e((string) $target['user_id']) ?>">
        <input type="hidden" name="confirmed" value="1">
        <?php if ($reset): ?>
            <div data-slot="typed-confirm">
                <label for="lp-reset-confirm"><?= t('Type “reset” to confirm') ?></label>
                <input type="text" id="lp-reset-confirm" name="confirmation" data-slot="control" pattern="reset" required autocomplete="off">
            </div>
        <?php endif ?>
        <div class="form-actions">
            <button type="submit" class="btn btn-red"><?= $reset ? t('Reset this season\'s board') : t('Remove scores') ?></button>
            <a href="<?= $this->url->href('ModerationController', 'index', ['plugin' => 'LanParty']) ?>"><?= t('Cancel') ?></a>
        </div>
    </form>
</div>
