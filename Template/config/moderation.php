<div class="page-header"><h2><?= t('LAN Party scores') ?></h2></div>
<p class="form-help"><?= t('Games report their own scores, so a player can send one they did not earn. Remove a player\'s scores for a game, or leave the player empty to reset the whole board. This cannot be undone.') ?></p>
<?php if ($games === []): ?>
    <p class="alert"><?= t('No game keeps scores.') ?></p>
<?php else: ?>
<form method="post" action="<?= $this->url->href('ModerationController', 'remove', ['plugin' => 'LanParty']) ?>" autocomplete="off">
    <?= $this->form->csrf() ?>
    <label for="lp-mod-game"><?= t('Game') ?></label>
    <select id="lp-mod-game" name="game_slug" required>
        <?php foreach ($games as $slug => $title): ?>
        <option value="<?= $this->text->e($slug) ?>"><?= $this->text->e($title) ?></option>
        <?php endforeach ?>
    </select>
    <label for="lp-mod-user"><?= t('Player') ?></label>
    <select id="lp-mod-user" name="user_id">
        <option value=""><?= t('Everyone (reset the board)') ?></option>
        <?php foreach ($players as $id => $name): ?>
        <option value="<?= (int) $id ?>"><?= $this->text->e($name) ?></option>
        <?php endforeach ?>
    </select>
    <label><input type="checkbox" name="confirm" value="1" required> <?= t('Yes, delete these scores') ?></label>
    <div class="form-actions">
        <button type="submit" class="btn btn-red"><?= t('Remove scores') ?></button>
    </div>
</form>
<?php endif ?>

<div class="page-header"><h2><?= t('Events') ?></h2></div>
<?php
$localTime = fn ($timestamp, string $format) => (new DateTimeImmutable('@'.$timestamp))->setTimezone($eventTimezone)->format($format);
$eventGame = $editEvent['game_slug'] ?? '';
?>
<p class="form-help"><?= t('Times are in %s.', $this->text->e($eventTimezone->getName())) ?></p>
<?php if ($events !== []): ?>
    <ul>
        <?php foreach ($events as $event): ?>
            <?php $scope = $event['game_slug']; ?>
            <li>
                <strong><?= $this->text->e($event['title']) ?></strong>
                <span><?= $scope === null ? t('All games') : $this->text->e($games[$scope] ?? $scope) ?></span>
                <span><?= $localTime($event['starts_at'], 'Y-m-d H:i:s') ?> &ndash; <?= $localTime($event['ends_at'], 'Y-m-d H:i:s') ?></span>
                <a href="<?= $this->url->href('ModerationController', 'index', ['plugin' => 'LanParty', 'event_id' => (int) $event['id']]) ?>"><?= t('Edit') ?></a>
                <?php if ($event['starts_at'] < $now && $now < $event['ends_at']): ?>
                    <form method="post" action="<?= $this->url->href('ModerationController', 'endEvent', ['plugin' => 'LanParty']) ?>">
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
                        <button type="submit" class="btn"><?= t('End event') ?></button>
                    </form>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<form method="post" action="<?= $this->url->href('ModerationController', 'saveEvent', ['plugin' => 'LanParty']) ?>">
    <?= $this->form->csrf() ?>
    <?php if ($editEvent !== null): ?>
        <input type="hidden" name="event_id" value="<?= (int) $editEvent['id'] ?>">
    <?php endif ?>
    <label for="lp-event-title"><?= t('Title') ?></label>
    <input type="text" id="lp-event-title" name="title" value="<?= $this->text->e($editEvent['title'] ?? '') ?>" required>
    <label for="lp-event-game"><?= t('Game') ?></label>
    <select id="lp-event-game" name="game_slug">
        <option value=""><?= t('All games') ?></option>
        <?php if ($eventGame !== '' && ! isset($games[$eventGame])): ?>
            <option value="<?= $this->text->e($eventGame) ?>" selected><?= $this->text->e($eventGame) ?></option>
        <?php endif ?>
        <?php foreach ($games as $slug => $title): ?>
            <option value="<?= $this->text->e($slug) ?>"<?= $eventGame === $slug ? ' selected' : '' ?>><?= $this->text->e($title) ?></option>
        <?php endforeach ?>
    </select>
    <label for="lp-event-start"><?= t('Start time') ?></label>
    <input type="datetime-local" id="lp-event-start" name="starts_at" step="1" value="<?= $editEvent === null ? '' : $localTime($editEvent['starts_at'], 'Y-m-d\TH:i:s') ?>" required>
    <label for="lp-event-end"><?= t('End time') ?></label>
    <input type="datetime-local" id="lp-event-end" name="ends_at" step="1" value="<?= $editEvent === null ? '' : $localTime($editEvent['ends_at'], 'Y-m-d\TH:i:s') ?>" required>
    <div class="form-actions">
        <button type="submit" class="btn btn-blue"><?= $editEvent === null ? t('Create event') : t('Save event') ?></button>
        <?php if ($editEvent !== null): ?>
            <a href="<?= $this->url->href('ModerationController', 'index', ['plugin' => 'LanParty']) ?>"><?= t('Cancel') ?></a>
        <?php endif ?>
    </div>
</form>
