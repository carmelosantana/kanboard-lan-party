<?php
$action = $this->url->href('LanPartyPeersController', 'update', ['plugin'=>'LanParty']);
$escape = fn ($value) => $this->text->e($value);
$label = fn ($name) => $escape($copy[$name]);
?>
<h2><?= $label('peers.heading') ?></h2>
<p><?= $label('peers.intro') ?> <?= $label('federation.notice.mtls_required') ?></p>
<?php if ($result !== null): ?>
<pre><?= $escape(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
<?php endif ?>
<form action="<?= $action ?>" method="post">
    <?= $this->form->csrf() ?>
    <label><?= $label('peers.field.origin') ?><input name="origin" type="url" required></label>
    <p><?= $label('peers.field.origin_help') ?></p>
    <label><?= $label('peers.field.invitation') ?><textarea name="invitation"></textarea></label>
    <p><?= $label('peers.field.invitation_help') ?></p>
    <label><input type="checkbox" name="verified" value="1" required> <?= $label('peers.field.fingerprint_help') ?></label>
    <button class="btn btn-blue" name="command" value="approve"><?= $label('peers.action.approve') ?></button>
</form>
<form action="<?= $action ?>" method="post">
    <?= $this->form->csrf() ?>
    <p><?= sprintf($label('peers.outbox.pending'), $pending) ?></p>
    <p data-lp-failed="<?= $failed ?>"><?= sprintf($label('peers.outbox.failed'), $failed) ?></p>
    <button class="btn" name="command" value="retry"><?= $label('peers.action.retry_deliveries') ?></button>
</form>
<?php foreach ($peers as $origin=>$info): ?>
    <h3><?= $escape($origin) ?> · <?= $label('peers.status.'.$info['status']) ?></h3>
    <?php if ($info['status'] === 'revoked') continue ?>
    <form action="<?= $action ?>" method="post">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="origin" value="<?= $escape($origin) ?>">
        <button class="btn btn-red" name="command" value="revoke"><?= $label('peers.action.revoke') ?></button>
        <?php if ($info['status'] === 'approved'): ?>
            <button class="btn" name="command" value="games.list"><?= $label('peers.games.heading') ?></button>
        <?php endif ?>
    </form>
    <?php if ($info['status'] === 'pending') continue ?>
    <p><?= $label('peers.games.intro') ?> <?= $label('peers.games.help') ?></p>
    <?php foreach ($games as $slug=>$game): $entry = $info['games'][$slug] ?? []; ?>
        <form action="<?= $action ?>" method="post">
            <?= $this->form->csrf() ?>
            <input type="hidden" name="origin" value="<?= $escape($origin) ?>">
            <input type="hidden" name="slug" value="<?= $escape($slug) ?>">
            <strong><?= $escape($slug) ?></strong>
            <label><?= $label('peers.games.field.publisher_id') ?><input type="url" name="game_id" value="<?= $escape($entry['game_id'] ?? '') ?>"></label>
            <label><?= $label('peers.games.field.protocols') ?><input type="text" name="protocols" value="<?= $escape(implode(', ', $entry['protocols'] ?? [])) ?>"></label>
            <button class="btn" name="command" value="map"><?= t('Save') ?></button>
        </form>
    <?php endforeach ?>
<?php endforeach ?>
