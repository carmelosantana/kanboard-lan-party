<?php
$esc = fn ($s) => $this->text->e($s);
$label = fn ($key) => $esc($copy[$key]);
$action = $this->url->href('LanPartyRoomController','update',['plugin'=>'LanParty']);
$form = function ($command,$text,$host = '',$id = '',$player = '') use ($slug,$action,$esc,$label) { ?>
    <form action="<?= $action ?>" method="post">
        <?= $this->form->csrf() ?>
        <?php foreach (['slug'=>$slug,'command'=>$command,'peer'=>$host,'room'=>$id,'player'=>$player] as $name=>$value): ?>
            <input type="hidden" name="<?= $name ?>" value="<?= $esc($value) ?>">
        <?php endforeach ?>
        <button class="btn"><?= $text === null ? $esc(t('Invite')) : $label($text) ?> <?= $esc($host) ?> <?= $esc($player) ?></button>
    </form>
<?php }; ?>
<h2><?= $label('rooms.heading') ?> · <?= $esc($slug) ?></h2>
<?= $this->url->link(t('Play'),'LauncherController','game',['plugin'=>'LanParty','slug'=>$slug]) ?>
<?php if ($joinFailed): ?>
    <p role="alert"><?= $label('rooms.state.unavailable') ?></p>
<?php endif ?>
<?php if ($handoff): ?>
    <form method="post" action="<?= $esc($handoff['action']) ?>" data-lp-handoff
          data-seconds="<?= max(0,min(30,$handoff['expires_at']-time())) ?>"
          data-held="<?= $label('rooms.reservation.held') ?>" data-expired="<?= $label('rooms.reservation.expired') ?>">
        <p data-countdown><?= $label('rooms.handoff.notice') ?></p>
        <?php foreach (['room','attempt','proof'] as $field): ?>
            <input type="hidden" name="<?= $field ?>" value="<?= $esc($handoff[$field]) ?>">
        <?php endforeach ?>
        <button class="btn btn-blue"><?= $label('rooms.action.continue') ?></button>
    </form>
    <?= $this->asset->js('plugins/LanParty/Assets/js/lanparty-room.js') ?>
    <?php $form('leave','rooms.action.leave',$peer,$room) ?>
<?php elseif (!$hosts): ?>
    <p><?= $label('rooms.reservation.no_adapter') ?></p>
<?php elseif ($room && isset($hosts[$peer]) && !in_array($room,$owned,true)): ?>
    <?php $form('join','rooms.action.join',$peer,$room) ?>
    <?php $form('leave','rooms.action.leave',$peer,$room) ?>
<?php else: ?>
    <?php foreach ($hosts as $host=>$mapping) $form('create','rooms.action.create',$host) ?>
<?php endif ?>
<?php foreach ($owned as $id): ?>
    <h3><?= $esc($id) ?> · <?= $label('rooms.visibility.friends') ?></h3>
    <?php if (isset($launch)): ?>
        <?= $this->url->link(t('Play'),$launch['controller'],$launch['action'],['plugin'=>$launch['plugin'],'room'=>$id],false,'btn btn-blue') ?>
    <?php endif ?>
    <?php foreach ($friends as $friend) $form('invite',null,$friend['peer'],$id,$friend['player']) ?>
    <?php $form('close','rooms.action.close','',$id) ?>
<?php endforeach ?>
