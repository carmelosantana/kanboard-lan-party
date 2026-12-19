<div class="lp-launcher">
    <nav class="margin-bottom">
        <?= $this->url->link(t('Scores'), 'ScoresController', 'index', ['plugin' => 'LanParty'], false, 'btn') ?>
        <?php $federation = require __DIR__.'/../../Locale/en_US/federation.php' ?>
        <?= $this->url->link($this->text->e($federation['identity.heading']), 'LanPartyIdentityController', 'index', ['plugin' => 'LanParty'], false, 'btn') ?>
        <?php if (getenv('LANPARTY_ORIGIN')): ?>
            <?= $this->url->link($this->text->e($federation['social.friends.heading'].' · '.$federation['social.inbox.heading']),
                'LanPartySocialController','index',['plugin'=>'LanParty'],false,'btn') ?>
        <?php endif ?>
    </nav>
<?php if ($hero === null): ?>
    <?= $this->lanpartyKit->empty(t('No games installed'), '') ?>
<?php else: ?>
    <div data-slot="stage" data-kind="hero">
        <img data-slot="media-hero-art" src="<?= $this->text->e($this->url->dir().$hero['base_url'].($hero['art']['hero'] ?? $hero['art']['cover'])) ?>" alt="">
        <div data-slot="media-hero-body">
            <h2><?= $this->text->e($hero['title']) ?></h2>
            <?php if (! empty($hero['tagline'])): ?>
                <p><?= $this->text->e($hero['tagline']) ?></p>
            <?php endif ?>
            <a class="btn btn-blue" href="<?= $this->url->href('LauncherController', 'game', ['plugin' => 'LanParty', 'slug' => $hero['slug']]) ?>"><?= t('Play') ?></a>
        </div>
    </div>
    <?php foreach ($rows as $label => $games): ?>
        <?= $this->render('LanParty:launcher/row', ['label' => $label, 'games' => $games, 'bests' => $bests]) ?>
    <?php endforeach ?>
<?php endif ?>
</div>
