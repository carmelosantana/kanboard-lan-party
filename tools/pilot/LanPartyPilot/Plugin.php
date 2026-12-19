<?php
namespace Kanboard\Plugin\LanPartyPilot;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\LanParty\Model\GameAdapter;
use Kanboard\Plugin\LanPartyPilot\Model\{PilotMatch, PilotSignaling, PilotSession};

final class Plugin extends Base
{
    public function initialize(): void
    {
        $c = $this->container;
        $c['pilotSession'] = fn () => new PilotSession();
        $c['pilotMatch'] = fn ($c) => new PilotMatch($c['db']->getConnection());
        $c['pilotSignaling'] = fn ($c) => new PilotSignaling($c['db']->getConnection(),
            fn ($room) => $c['lanpartyRooms']->roster($room),
            fn ($room,$member) => $c['lanpartyRooms']->exit($room,$member));
        $games = $c['lanpartyGames'] ?? [];
        $adapters = $c['lanpartyAdapters'] ?? [];
        foreach (['turn','direct'] as $mode) {
            $slug = $mode.'-race';
            $games[] = ['plugin'=>'LanPartyPilot','path'=>__DIR__.'/Games/'.$slug];
            $path = 'lanparty/pilot/'.$mode;
            $this->route->addRoute($path,'PilotMatchController',$mode,'LanPartyPilot');
            $this->route->addRoute($path.'/enter','PilotMatchController',$mode.'Entry','LanPartyPilot');
            $this->applicationAccessMap->add('PilotMatchController',$mode.'Entry',Role::APP_PUBLIC);
            $adapters[$slug] = new GameAdapter($slug.'/1','/'.$path.'/enter',
                fn ($room,$seat) => $c['pilotMatch']->admit($room,$seat),
                fn ($room,$seat) => $c['pilotMatch']->release($room,$seat),
                fn ($room,$result) => $c['pilotMatch']->finish($room,$result),
                'race',2,true);
        }
        $c['lanpartyGames'] = $games;
        $c['lanpartyAdapters'] = $adapters;
        $this->route->addRoute('lanparty/pilot/action','PilotMatchController','action','LanPartyPilot');
        $this->applicationAccessMap->add('PilotMatchController','action',Role::APP_PUBLIC);
    }

    public function getPluginName(): string { return 'LanPartyPilot'; }
    public function getPluginDescription(): string { return 'Turn Race and Direct Race'; }
    public function getPluginVersion(): string { return '1.0.0'; }
    public function getPluginAuthor(): string { return 'Carmelo Santana'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
