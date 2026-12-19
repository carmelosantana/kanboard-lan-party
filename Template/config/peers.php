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
            <?php if (!empty($game['scoring']['shared'])): ?>
                <p><?= $label('scores.shared.heading') ?> · <code>score/1</code></p>
            <?php endif ?>
            <button class="btn" name="command" value="map"><?= t('Save') ?></button>
        </form>
    <?php endforeach ?>
    <?php if (!empty($verifiers[$origin])): ?>
        <h4><?= $label('scores.verifier.heading') ?></h4>
        <p><?= $label('scores.verifier.intro') ?></p>
        <?php foreach ($verifiers[$origin] as $id=>$policy): ?>
            <form action="<?= $action ?>" method="post">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="origin" value="<?= $escape($origin) ?>">
                <input type="hidden" name="game_id" value="<?= $escape($id) ?>">
                <input type="hidden" name="ruleset" value="<?= $escape($policy['ruleset']) ?>">
                <input type="hidden" name="enabled" value="<?= $policy['approved'] ? 0 : 1 ?>">
                <p><?= $escape($id) ?> · <?= t('Ruleset') ?> <?= $escape($policy['ruleset']) ?></p>
                <button class="btn" name="command" value="score.verifier">
                    <?= $label($policy['approved'] ? 'scores.verifier.revoke' : 'scores.verifier.approve') ?>
                </button>
            </form>
        <?php endforeach ?>
    <?php endif ?>
<?php endforeach ?>
<?php if ($runs): ?>
    <h3><?= $label('scores.shared.heading') ?></h3>
    <?php foreach ($runs as $run): ?>
        <details>
            <summary>
                <?php if ($run['reported_by'] !== null): ?><strong><?= $escape($copy['scores.moderation.reported'] ?? t('Reported')) ?></strong><?php endif ?>
                <?= $escape($run['name']) ?> · <?= (int) $run['score'] ?> · <?= $escape($run['origin']) ?> · <?= $escape($run['run_ref']) ?>
            </summary>
            <p><?= $escape($run['game_id']) ?> · <?= t('Ruleset') ?> <?= $escape($run['ruleset']) ?>
                · <?= $escape($run['mode']) ?> · <?= $escape($run['list']) ?> · <?= gmdate('c', (int) $run['finished_at']) ?></p>
            <?php if ($run['issuer']): ?>
                <p><?= $escape($run['issuer']) ?> · <?= $escape($run['attested_game']) ?> · <?= $escape($run['attested_ruleset']) ?>
                    · <?= $escape($run['evidence_ref']) ?></p>
            <?php endif ?>
            <form action="<?= $action ?>" method="post">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="run_id" value="<?= $escape($run['id']) ?>">
                <?php if ($run['board_evidence'] !== null): ?>
                    <p><?= $label('scores.shared.badge.verified') ?> · <?= $escape($run['board_evidence']) ?></p>
                <?php else: ?>
                    <label><?= $escape($copy['scores.moderation.evidence'] ?? t('Evidence reference')) ?>
                        <input name="evidence_ref" maxlength="255" required>
                    </label>
                    <button class="btn" name="command" value="score.verify"><?= $escape($copy['scores.moderation.verify'] ?? t('Confirm board verification')) ?></button>
                <?php endif ?>
                <button class="btn btn-red" name="command" value="score.delist" formnovalidate><?= $label('scores.moderation.delist') ?></button>
            </form>
        </details>
    <?php endforeach ?>
<?php endif ?>
