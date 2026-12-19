<?php
$escape = fn ($value) => $this->text->e($value);
$label = fn ($key,...$args) => $escape(sprintf($copy[$key], ...$args));
$back = ['plugin'=>'LanParty','slug'=>$slug];
?>
<h2><?= $label('saves.heading') ?> · <?= $this->url->link($escape($game['title']),'LauncherController','game',$back) ?></h2>
<p><?= $label('saves.intro') ?></p>
<?php if (!$options): ?>
    <p><?= $label('saves.opt_in.disabled') ?></p>
    <?= $this->url->link($copy['identity.heading'],'LanPartyIdentityController','index',['plugin'=>'LanParty']) ?>
<?php endif ?>
<?php foreach ($options as $peer=>$entry): ?>
    <form action="<?= $this->url->href('LanPartySyncController','update',['plugin'=>'LanParty']) ?>" method="post">
        <?= $this->form->csrf() ?>
        <?php foreach (['slug'=>$slug,'peer'=>$peer,'link_id'=>$entry['link_id'],'game_id'=>$entry['game_id']] as $key=>$value): ?>
            <input type="hidden" name="<?= $key ?>" value="<?= $escape($value) ?>">
        <?php endforeach ?>
        <h3><?= $escape($peer) ?></h3>
        <p><?= $escape($entry['game_id']) ?></p>
        <?php if ($peer === $selected && isset($result['choice'])): ?>
            <h4><?= $label('saves.conflict.title',$game['title']) ?></h4>
            <p><?= $label('saves.conflict.body') ?></p>
            <p><?= $label('saves.conflict.home_copy',$peer,gmdate('c',$result['home'])) ?></p>
            <p><?= $label('saves.conflict.local_draft',$origin,gmdate('c',$result['local'])) ?></p>
            <input type="hidden" name="choice" value="<?= $escape($result['choice']) ?>">
            <button class="btn" name="command" value="home"><?= $label('saves.conflict.keep_home') ?></button>
            <button class="btn" name="command" value="local"><?= $label('saves.conflict.keep_local') ?></button>
            <?= $this->url->link($copy['saves.conflict.cancel'],'LanPartySyncController','index',$back) ?>
        <?php elseif ($peer === $selected && isset($result['error'])): ?>
            <p role="alert"><?= $label(match ($result['error']) {
                'conflict'=>'saves.conflict.changed_again', 'forbidden'=>'saves.opt_in.disabled',
                'bad_request'=>'saves.error.incompatible_format', 'too_large'=>'saves.error.too_large',
                default=>'federation.status.offline',
            }) ?></p>
        <?php elseif ($peer === $selected && isset($result['ok'])): ?>
            <p role="status"><?= $label('saves.status.synced',$peer) ?></p>
        <?php endif ?>
        <?php if (!$entry['enabled']): ?>
            <button class="btn" name="command" value="allow"><?= $label('saves.opt_in.label',$peer,$game['title']) ?></button>
        <?php else: ?>
            <?php if ($entry['home'] === $peer): ?>
                <button class="btn btn-blue" name="command" value="sync"><?= $label('saves.heading') ?></button>
            <?php endif ?>
            <button class="btn" name="command" value="disable"><?= t('Disable') ?></button>
        <?php endif ?>
    </form>
<?php endforeach ?>
