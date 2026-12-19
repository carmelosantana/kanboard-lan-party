<?php
$direct = $slug === 'direct-race';
$game = $direct ? 'pilot.direct' : 'pilot.turn';
$escape = fn ($value) => $this->text->e($value);
$label = fn ($key) => $escape($copy[$key]);
$messages = array_filter($copy, static fn ($key) =>
    str_starts_with($key, 'pilot.') || str_starts_with($key, 'rooms.status.') ||
    $key === 'rooms.state.unavailable' || ($direct && str_starts_with($key, 'webrtc.')), ARRAY_FILTER_USE_KEY);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title><?= $label($game.'.title') ?></title>
    <?= $this->asset->css('plugins/LanPartyPilot/Assets/css/play.css') ?>
</head>
<body>
<main id="race" data-slug="<?= $escape($slug) ?>" data-seat="<?= (int) $seat ?>"
      data-room="<?= $escape($room) ?>" data-csrf="<?= $escape($csrf) ?>"
      data-endpoint="<?= $escape($endpoint) ?>" data-policy="<?= $escape($policy) ?>"
      <?php if ($direct && $stun !== ''): ?>data-stun="<?= $escape($stun) ?>"<?php endif ?>
      data-copy="<?= $escape(json_encode($messages, JSON_THROW_ON_ERROR)) ?>">
    <header>
        <strong><?= $label('pilot.banner.test_only') ?></strong>
        <?= $label('pilot.banner.untested') ?>
    </header>
    <h1><?= $label($game.'.title') ?></h1>
    <p><?= $label($game.'.intro') ?></p>
    <?php if ($direct): ?>
        <section id="consent" aria-labelledby="disclosure">
            <h2 id="disclosure"><?= $label('webrtc.consent.title') ?></h2>
            <p><?= $label('webrtc.consent.disclosure') ?></p>
            <?php if ($stun !== ''): ?>
                <p><?= $escape(sprintf($copy['webrtc.consent.stun'],$stun)) ?></p>
            <?php endif ?>
            <p><?= $label('webrtc.scores.peer_only_local') ?></p>
            <p id="connection" role="status"></p>
            <div class="actions">
                <button id="accept" disabled><?= $label('webrtc.consent.accept') ?></button>
                <button id="decline" class="secondary" disabled><?= $label('webrtc.consent.decline') ?></button>
                <button id="withdraw" class="secondary" hidden><?= $label('webrtc.consent.withdraw') ?></button>
            </div>
        </section>
    <?php endif ?>
    <section id="track" hidden>
        <h2 id="target"></h2>
        <?php foreach ([$seat => t('You'), 1 - $seat => t('Opponent')] as $index => $name): ?>
            <label class="lane">
                <?= $escape($name) ?>
                <progress id="lane-<?= $index ?>"></progress>
                <span id="position-<?= $index ?>"></span>
            </label>
        <?php endforeach ?>
    </section>
    <p id="status" role="status"><?= $label('pilot.waiting') ?></p>
    <div class="actions">
        <?php foreach ([1, 2, 3] as $step): ?>
            <button id="step-<?= $step ?>" disabled><?= $escape(sprintf($copy['pilot.advance'], $step)) ?></button>
        <?php endforeach ?>
    </div>
    <footer>
        <button id="leave" class="secondary"><?= $label('rooms.action.leave') ?></button>
        <?php if ($roomUrl !== ''): ?>
            <a href="<?= $escape($roomUrl) ?>"><?= $label('rooms.heading') ?></a>
        <?php endif ?>
    </footer>
</main>
<?= $this->asset->js('plugins/LanPartyPilot/Assets/js/turn-race.js') ?>
<?php if ($direct): ?>
    <?= $this->asset->js('plugins/LanPartyPilot/Assets/js/direct-race.js') ?>
<?php endif ?>
<?= $this->asset->js('plugins/LanPartyPilot/Assets/js/play.js') ?>
</body>
</html>
