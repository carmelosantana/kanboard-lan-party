<?php $min = $game['players']['min']; $max = $game['players']['max'] ?>
<li data-slot="media-card" data-ratio="poster">
    <a data-slot="media-card-link" href="<?= $this->url->href('LauncherController', 'game', ['plugin' => 'LanParty', 'slug' => $game['slug']]) ?>">
        <span data-slot="media-card-art"><img src="<?= $this->text->e($this->url->dir().$game['base_url'].$game['art']['cover']) ?>" alt="" loading="lazy" decoding="async"></span>
        <span data-slot="media-card-title"><?= $this->text->e($game['title']) ?></span>
    </a>
    <?php if (empty($game['launch_out']) && $best !== null): ?>
        <span data-slot="media-card-meta"><?= t('Your best') ?> <?= (int) $best ?></span>
    <?php endif ?>
    <?= $this->lanpartyKit->pill($min === $max ? $min.'P' : $min.'–'.$max.'P') ?>
    <?php if (! empty($game['launch_out'])): ?>
        <?= $this->lanpartyKit->pill(t('Own page')) ?>
    <?php endif ?>
</li>
