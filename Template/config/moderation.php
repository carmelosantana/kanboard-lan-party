<div class="page-header"><h2><?= t('LAN Party scores') ?></h2></div>
<div data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <p><?= t('Choosing a player removes their scores for this game across all seasons.') ?></p>
    </div>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Events') ?></h3></header>
        <?php
        $localTime = fn ($timestamp, string $format) => (new DateTimeImmutable('@'.$timestamp))->setTimezone($eventTimezone)->format($format);
        $eventGame = $editEvent['game_slug'] ?? '';
        $timeDescription = t('Times are in %s.', $this->text->e($eventTimezone->getName()));
        ?>
        <div data-part="body">
            <div data-slot="record-list">
                <?php foreach ($events as $event): ?>
                    <?php $scope = $event['game_slug']; ?>
                    <div data-part="record">
                        <strong data-part="title"><?= $this->text->e($event['title']) ?></strong>
                        <div data-part="meta">
                            <span><?= $scope === null ? t('All games') : $this->text->e($games[$scope] ?? $scope) ?></span>
                            <span><?= $localTime($event['starts_at'], 'Y-m-d H:i:s') ?> &ndash; <?= $localTime($event['ends_at'], 'Y-m-d H:i:s') ?></span>
                        </div>
                        <div data-part="actions">
                            <a href="<?= $this->url->href('ModerationController', 'index', ['plugin' => 'LanParty', 'event_id' => (int) $event['id']]) ?>"><?= t('Edit') ?></a>
                            <?php if ($event['starts_at'] < $now && $now < $event['ends_at']): ?>
                                <form method="post" action="<?= $this->url->href('ModerationController', 'endEvent', ['plugin' => 'LanParty']) ?>">
                                    <?= $this->form->csrf() ?>
                                    <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
                                    <button type="submit" class="btn"><?= t('End event') ?></button>
                                </form>
                            <?php endif ?>
                        </div>
                    </div>
                <?php endforeach ?>

                <form data-part="editor" method="post" action="<?= $this->url->href('ModerationController', 'saveEvent', ['plugin' => 'LanParty']) ?>">
                    <?= $this->form->csrf() ?>
                    <?php if ($editEvent !== null): ?>
                        <input type="hidden" name="event_id" value="<?= (int) $editEvent['id'] ?>">
                    <?php endif ?>
                    <div data-slot="setting" data-width="md">
                        <label for="lp-event-title"><?= t('Title') ?></label>
                        <p class="form-help" data-part="desc" id="lp-event-title-desc"><?= t('Enter an event title of up to 60 characters.') ?></p>
                        <div data-part="control">
                            <input data-slot="control" type="text" id="lp-event-title" name="title" value="<?= $this->text->e($editEvent['title'] ?? '') ?>" aria-describedby="lp-event-title-desc" required>
                            <p data-part="error" hidden></p>
                        </div>
                    </div>
                    <div data-slot="setting" data-width="md">
                        <label for="lp-event-game"><?= t('Game') ?></label>
                        <p class="form-help" data-part="desc" id="lp-event-game-desc"><?= t('Choose which games the event covers.') ?></p>
                        <div data-part="control">
                            <select data-slot="control" id="lp-event-game" name="game_slug" aria-describedby="lp-event-game-desc">
                                <option value=""><?= t('All games') ?></option>
                                <?php if ($eventGame !== '' && ! isset($games[$eventGame])): ?>
                                    <option value="<?= $this->text->e($eventGame) ?>" selected><?= $this->text->e($eventGame) ?></option>
                                <?php endif ?>
                                <?php foreach ($games as $slug => $title): ?>
                                    <option value="<?= $this->text->e($slug) ?>"<?= $eventGame === $slug ? ' selected' : '' ?>><?= $this->text->e($title) ?></option>
                                <?php endforeach ?>
                            </select>
                        </div>
                    </div>
                    <div data-slot="setting" data-width="md">
                        <label for="lp-event-start"><?= t('Start time') ?></label>
                        <p class="form-help" data-part="desc" id="lp-event-start-desc"><?= $timeDescription ?></p>
                        <div data-part="control">
                            <input data-slot="control" type="datetime-local" id="lp-event-start" name="starts_at" step="1" value="<?= $editEvent === null ? '' : $localTime($editEvent['starts_at'], 'Y-m-d\TH:i:s') ?>" aria-describedby="lp-event-start-desc" required>
                            <p data-part="error" hidden></p>
                        </div>
                    </div>
                    <div data-slot="setting" data-width="md">
                        <label for="lp-event-end"><?= t('End time') ?></label>
                        <p class="form-help" data-part="desc" id="lp-event-end-desc"><?= $timeDescription ?></p>
                        <div data-part="control">
                            <input data-slot="control" type="datetime-local" id="lp-event-end" name="ends_at" step="1" value="<?= $editEvent === null ? '' : $localTime($editEvent['ends_at'], 'Y-m-d\TH:i:s') ?>" aria-describedby="lp-event-end-desc" required>
                            <p data-part="error" hidden></p>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-blue"><?= $editEvent === null ? t('Create event') : t('Save event') ?></button>
                        <?php if ($editEvent !== null): ?>
                            <a href="<?= $this->url->href('ModerationController', 'index', ['plugin' => 'LanParty']) ?>"><?= t('Cancel') ?></a>
                        <?php endif ?>
                    </div>
                </form>
            </div>
        </div>
    </section>

    <section data-slot="settings-section" data-tone="danger" data-own-actions id="lp-remove-scores">
        <header><h3><?= t('Remove scores') ?></h3></header>
        <div data-part="body">
            <?php if ($games === []): ?>
                <p class="alert"><?= t('No game keeps scores.') ?></p>
            <?php else: ?>
                <form method="get" action="<?= $this->url->href('ModerationController', 'confirmRemove', ['plugin' => 'LanParty'], false, 'lp-remove-scores') ?>" autocomplete="off">
                    <input type="hidden" name="controller" value="ModerationController">
                    <input type="hidden" name="action" value="confirmRemove">
                    <input type="hidden" name="plugin" value="LanParty">
                    <input type="hidden" name="select_target" value="1">
                    <div data-slot="setting" data-width="md">
                        <label for="lp-mod-game"><?= t('Game') ?></label>
                        <p class="form-help" data-part="desc" id="lp-mod-game-desc"><?= t('Only games that keep scores are listed.') ?></p>
                        <div data-part="control">
                            <select data-slot="control" id="lp-mod-game" name="game_slug" aria-describedby="lp-mod-game-desc" required>
                                <?php foreach ($games as $slug => $title): ?>
                                    <option value="<?= $this->text->e($slug) ?>"<?= ($selection['game_slug'] ?? null) === $slug ? ' selected' : '' ?>><?= $this->text->e($title) ?></option>
                                <?php endforeach ?>
                            </select>
                            <p data-part="error" hidden></p>
                        </div>
                    </div>
                    <div data-slot="setting" data-width="md">
                        <label for="lp-mod-user"><?= t('Player') ?></label>
                        <p class="form-help" data-part="desc" id="lp-mod-user-desc"><?= t('Leave empty to reset this season\'s board.') ?></p>
                        <div data-part="control">
                            <select data-slot="control" id="lp-mod-user" name="user_id" aria-describedby="lp-mod-user-desc">
                                <option value=""><?= t('Reset this season\'s board') ?></option>
                                <?php foreach ($players as $id => $name): ?>
                                    <option value="<?= (int) $id ?>"<?= ($selection['user_id'] ?? null) === (int) $id ? ' selected' : '' ?>><?= $this->text->e($name) ?></option>
                                <?php endforeach ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-blue"><?= t('Remove scores…') ?></button>
                    </div>
                </form>
                <?php if ($selection !== null): ?>
                    <?= $this->modal->confirm('trash-o', t('Confirm removal for %s in %s…',
                        $selection['user_id'] === '' ? t('everyone') : $this->text->e($players[$selection['user_id']]),
                        $this->text->e($games[$selection['game_slug']])),
                        'ModerationController', 'confirmRemove', $selection) ?>
                <?php endif ?>
            <?php endif ?>
        </div>
    </section>
</div>
