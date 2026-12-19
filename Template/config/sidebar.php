<li <?= $this->app->checkMenuSelection('ModerationController', 'index', 'LanParty') ?>>
    <?= $this->url->link(t('LAN Party'), 'ModerationController', 'index', ['plugin' => 'LanParty']) ?>
</li>
<li <?= $this->app->checkMenuSelection('LanPartyPeersController', 'index', 'LanParty') ?>>
    <?= $this->url->link((require __DIR__.'/../../Locale/en_US/federation.php')['peers.heading'], 'LanPartyPeersController', 'index', ['plugin' => 'LanParty']) ?>
</li>
