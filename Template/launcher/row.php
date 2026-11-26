<section>
    <h2><?= $this->text->e($label) ?></h2>
    <ul data-slot="media-grid" data-layout="strip" aria-label="<?= $this->text->e($label) ?>">
        <?php foreach ($games as $game): ?>
            <?= $this->render('LanParty:launcher/card', ['game' => $game, 'best' => $bests[$game['slug']] ?? null]) ?>
        <?php endforeach ?>
    </ul>
</section>
