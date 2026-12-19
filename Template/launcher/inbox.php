<?php
$action = $this->url->href('LanPartySocialController','update',['plugin'=>'LanParty']);
$index = $this->url->href('LanPartySocialController','index',['plugin'=>'LanParty']);
$esc = fn ($text) => $this->text->e($text);
$label = fn ($key,...$args) => $esc(sprintf($copy[$key],...$args));
$fields = function (array $params = []) use ($csrf,$esc) {
    foreach (['csrf_token'=>$csrf]+$params as $key=>$value): ?>
        <input type="hidden" name="<?= $key ?>" value="<?= $esc($value) ?>">
    <?php endforeach;
};
?>
<div class="lp-launcher">
    <nav class="margin-bottom">
        <?= $this->url->link(t('LAN Party'),'LauncherController','index',['plugin'=>'LanParty'],false,'btn') ?>
        <a class="btn" href="<?= $index ?>"><?= t('Refresh') ?></a>
    </nav>
    <h2><?= $label('social.friends.heading') ?></h2>
    <p><?= $label('social.friends.privacy_note') ?></p>
    <?php if ($failed): ?>
        <p role="alert"><?= $label('federation.error.stale_revision') ?></p>
    <?php endif ?>
    <?php if ($play): ?>
        <a class="btn btn-blue" href="<?= $this->url->href(...$play) ?>"><?= $play[0] === 'LauncherController' ? t('Play') : $label('rooms.action.join') ?></a>
    <?php endif ?>
    <form action="<?= $action ?>" method="post">
        <?php $fields() ?>
        <label><input type="checkbox" name="enabled" value="1" <?= $preferences['enabled'] ? 'checked' : '' ?>> <?= $label('social.presence.opt_in') ?></label>
        <label><input type="checkbox" name="hidden" value="1" <?= $preferences['hidden'] ? 'checked' : '' ?>> <?= $label('social.presence.appear_offline') ?></label>
        <p><?= $label('social.presence.appear_offline_help') ?></p>
        <button class="btn" name="command" value="settings"><?= t('Save') ?></button>
    </form>
    <?php if (!$hosts): ?>
        <p><?= $label('federation.status.local_only') ?></p>
    <?php else: ?>
        <p><?= $esc($origin) ?> · <?= $label('social.friends.player_id') ?> <code><?= $esc($player ?? '') ?></code></p>
        <?php if (!$player): ?>
            <form action="<?= $action ?>" method="post">
                <?php $fields() ?>
                <button class="btn" name="command" value="player"><?= $label('social.friends.create_player_id') ?></button>
            </form>
        <?php endif ?>
        <form action="<?= $action ?>" method="post">
            <?php $fields() ?>
            <label><?= $label('peers.field.origin') ?>
                <select name="peer">
                    <?php foreach ($hosts as $host): ?><option><?= $esc($host) ?></option><?php endforeach ?>
                </select>
            </label>
            <label><?= $label('social.friends.player_id') ?> <input name="player" required pattern="[a-f0-9]{64}" maxlength="64"></label>
            <button class="btn" name="command" value="request"><?= $label('social.friends.request') ?></button>
        </form>
    <?php endif ?>
    <?php foreach ($contacts as $friend):
        $address = ['peer'=>$friend['peer'],'player'=>$friend['player']];
        $who = implode(' · ',$address); ?>
        <h3><?= $esc($who) ?></h3>
        <form action="<?= $action ?>" method="post">
            <?php $fields($address) ?>
            <?php if ($friend['blocked']): ?>
                <button class="btn" name="command" value="unblock"><?= $label('social.friends.unblock') ?></button>
            <?php else: ?>
                <?php if (!$friend['local_yes']): ?>
                    <button class="btn" name="command" value="befriend"><?= $label('social.friends.accept') ?></button>
                    <button class="btn" name="command" value="remove"><?= $label('social.friends.decline') ?></button>
                <?php elseif (!$friend['remote_yes']): ?>
                    <?= $label('peers.status.pending') ?>
                    <button class="btn" name="command" value="remove"><?= $label('identity.link.cancel_action') ?></button>
                <?php else: ?>
                    <details><summary><?= $label('social.friends.remove') ?></summary>
                        <p><?= $label('social.friends.remove_confirm',$who) ?></p>
                        <button class="btn btn-red" name="command" value="remove"><?= $label('social.friends.remove') ?></button>
                    </details>
                <?php endif ?>
                <details><summary><?= $label('social.friends.block') ?></summary>
                    <p><?= $label('social.friends.block_confirm',$who) ?></p>
                    <button class="btn btn-red" name="command" value="block"><?= $label('social.friends.block') ?></button>
                </details>
            <?php endif ?>
        </form>
        <?php if ($friend['local_yes'] && $friend['remote_yes']): ?>
            <?php foreach ($challenges[$friend['peer']] ?? [] as $game): ?>
                <details><summary><?= $label('social.challenge.heading') ?> · <?= $esc($game['title']) ?></summary>
                    <form action="<?= $action ?>" method="post">
                        <?php $fields($address+['game_id'=>$game['game_id'],'ruleset'=>$game['rules']['ruleset']]) ?>
                        <label><?= $label('peers.games.field.protocols') ?>
                            <select name="protocol"><?php foreach ($game['protocols'] as $protocol): ?><option><?= $esc($protocol) ?></option><?php endforeach ?></select>
                        </label>
                        <label><?= $label('social.challenge.mode') ?>
                            <select name="mode"><?php foreach ($game['rules']['modes'] ?: [['id'=>'','label'=>t('Default')]] as $mode): ?>
                                <option value="<?= $esc($mode['id']) ?>"><?= $esc($mode['label']) ?></option>
                            <?php endforeach ?></select>
                        </label>
                        <label><?= $label('social.challenge.level') ?> <input name="level" required maxlength="32"></label>
                        <label><?= $label('social.challenge.seed') ?> <input name="seed" required maxlength="64"></label>
                        <label><?= $label('social.challenge.deadline') ?> <input name="deadline" type="datetime-local" required></label>
                        <button class="btn" name="command" value="challenge"><?= $label('social.challenge.send') ?></button>
                    </form>
                </details>
            <?php endforeach ?>
        <?php endif ?>
    <?php endforeach ?>
    <section data-lp-inbox="<?= $index ?>">
        <h3><?= $label('social.presence.heading') ?></h3>
        <?php foreach ($activity as ['friend'=>$friend,'status'=>$status,'ttl'=>$ttl,'join'=>$join]): ?>
            <p data-lp-ttl="<?= (int) $ttl ?>">
                <?= $esc($friend['peer'].' · '.$friend['player']) ?> · <?= $label($join ? 'social.presence.state.joinable' : 'social.presence.state.playing',$status['game_id']) ?>
                <?php if ($join): ?><a class="btn" href="<?= $this->url->href(...$join) ?>"><?= $label('rooms.action.join') ?></a><?php endif ?>
            </p>
        <?php endforeach ?>
        <h3><?= $label('social.inbox.heading') ?></h3>
        <?php if (!$invitations): ?><p><?= $label('social.inbox.empty') ?></p><?php endif ?>
        <?php foreach ($invitations as $id=>$entry):
            $offer = $entry['offer'];
            $who = $entry['peer'].' · '.$entry['player']; ?>
            <form action="<?= $action ?>" method="post" data-lp-ttl="<?= isset($offer['deadline']) ? max(0,$offer['deadline']-time()) : 20 ?>">
                <?php $fields(['invite_id'=>$id]) ?>
                <?php if ($entry['outgoing']): ?>
                    <?= $esc($who.' · '.$offer['game_id']) ?>
                    <button class="btn" name="command" value="cancel"><?= $label('social.inbox.cancel') ?></button>
                <?php else: ?>
                    <?= isset($offer['room']) ? $label('social.inbox.room_invite',$who,$offer['game_id'])
                        : $label('social.inbox.challenge',$who,$offer['game_id'],$offer['ruleset'],$offer['mode'],
                            $offer['level'],$offer['seed'],gmdate('Y-m-d H:i:s',$offer['deadline']).' UTC') ?>
                    <button class="btn" name="command" value="accept"><?= $label('social.inbox.accept') ?></button>
                    <button class="btn" name="command" value="decline"><?= $label('social.inbox.decline') ?></button>
                <?php endif ?>
            </form>
        <?php endforeach ?>
    </section>
</div>
<?= $this->asset->js('plugins/LanParty/Assets/js/lanparty-social.js') ?>
