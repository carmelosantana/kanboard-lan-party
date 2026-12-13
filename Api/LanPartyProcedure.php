<?php
namespace Kanboard\Plugin\LanParty\Api;

use Kanboard\Plugin\LanParty\Model\ProcedureModel;
use Pimple\Container;

final class LanPartyProcedure
{
    private readonly ProcedureModel $model;

    public function __construct(Container $container)
    {
        $this->model = new ProcedureModel($container);
    }

    public function getLanPartyGames(): array
    {
        return $this->model->games();
    }

    public function getLanPartySave($slug): ?array
    {
        return $this->model->saveForCaller($slug);
    }

    public function getLanPartyScores($slug, $mode = '', $list = 'humans', $limit = 10): ?array
    {
        return $this->model->scores($slug, $mode, $list, $limit);
    }
}
