<?php
$action = $this->url->href('LanPartyIdentityController', 'update', ['plugin'=>'LanParty']);
$escape = fn ($value) => $this->text->e($value);
$label = fn ($key, ...$args) => $escape(sprintf($copy[$key], ...$args));
?>
<div class="lp-launcher">
    <nav class="margin-bottom">
        <?= $this->url->link(t('LAN Party'), 'LauncherController', 'index', ['plugin'=>'LanParty'], false, 'btn') ?>
        <?= $this->url->link(t('Refresh'), 'LanPartyIdentityController', 'index', ['plugin'=>'LanParty'], false, 'btn') ?>
    </nav>
    <h2><?= $label('identity.heading') ?></h2>
    <p><?= $label('identity.intro') ?> <?= $label('identity.home.recovery_note') ?></p>
    <?php if ($notice): ?>
        <p role="status"><?= $escape($notice) ?></p>
    <?php elseif (!$hosts): ?>
        <p><?= $label('federation.status.local_only') ?></p>
    <?php elseif (!$auth): ?>
        <p><?= $label('identity.link.expired') ?></p>
    <?php endif ?>
    <?php if ($sharing): ?>
        <h3><?= $label('scores.shared.heading') ?></h3>
        <p><?= $label('scores.shared.browser_local_note') ?></p>
        <?php foreach ($sharing as $gameId=>$option): ?>
            <form action="<?= $action ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="game_id" value="<?= $escape($gameId) ?>">
                <label><input type="checkbox" name="enabled" value="1" <?= $option['enabled'] ? 'checked' : '' ?>>
                    <?= $label('scores.shared.opt_in.label', $option['title']) ?></label>
                <p><?= $escape($gameId) ?> · <?= $escape(implode(', ', $option['peers'])) ?></p>
                <?php if (!$option['enabled']): ?><p><?= $label('scores.shared.opt_out.notice') ?></p><?php endif ?>
                <button class="btn" name="command" value="score.allow"><?= t('Save') ?></button>
            </form>
        <?php endforeach ?>
    <?php endif ?>
    <?php foreach ($hosts as $host => ['active'=>$active, 'pending'=>$pending, 'code'=>$code]): ?>
        <h3><?= $escape($host) ?></h3>
        <?php if ($active): ?>
            <p><?= $label('identity.link.success', $active['remote_name'], $host) ?></p>
            <p><?= $label('identity.home.label') ?> · <?= $escape($active['home']) ?></p>
            <details>
                <summary><?= $label('identity.unlink.confirm_title', $host) ?></summary>
                <form action="<?= $action ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                    <input type="hidden" name="peer" value="<?= $escape($host) ?>">
                    <input type="hidden" name="link_id" value="<?= $escape($active['link_id']) ?>">
                    <p><?= $label('identity.unlink.confirm_body', $host) ?></p>
                    <button class="btn btn-red" name="command" value="unlink"><?= $label('identity.unlink.action') ?></button>
                </form>
            </details>
        <?php endif ?>
        <?php if (!$auth) continue ?>
        <form action="<?= $action ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="peer" value="<?= $escape($host) ?>">
            <?php if ($pending): ?>
                <input type="hidden" name="link_id" value="<?= $escape($pending['link_id']) ?>">
                <p><?= $label('identity.home.label') ?> · <?= $escape($pending['home']) ?></p>
                <p><?= $label('identity.link.confirm_title') ?> · <?= $escape($pending['home']) ?> → <?= $escape($pending['home'] === $host ? $origin : $host) ?></p>
                <?php if ($code): ?>
                    <p><?= t('Code') ?> · <code><?= $escape($code) ?></code></p>
                <?php endif ?>
                <?php if ($pending['state'] === 'claimed'): ?>
                    <p><?= $label('identity.link.confirm_body', $pending['local_name'], $origin, $pending['remote_name'], $host) ?></p>
                    <button class="btn btn-blue" name="command" value="confirm"><?= $label('identity.link.confirm_action') ?></button>
                <?php endif ?>
                <button class="btn" name="command" value="cancel"><?= $label('identity.link.cancel_action') ?></button>
            <?php else: ?>
                <p><?= $label('identity.home.label') ?> · <?= $escape($origin) ?></p>
                <button class="btn" name="command" value="begin"><?= $label('identity.link.begin') ?></button>
                <label><?= $label('identity.home.label') ?> · <?= $escape($host) ?> · <?= t('Code') ?>
                    <input name="code" autocomplete="off" maxlength="32">
                </label>
                <button class="btn" name="command" value="claim"><?= t('Continue') ?></button>
            <?php endif ?>
        </form>
    <?php endforeach ?>
</div>
