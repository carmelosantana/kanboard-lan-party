<?php
namespace Kanboard\Plugin\LanParty\Api;

use Kanboard\Plugin\LanParty\Model\ProcedureModel;
use Pimple\Container;

final class LanPartyProcedure
{
    /** The JSON-RPC procedures this class answers; nothing else on it is reachable. */
    public const METHODS = ['getLanPartyGames', 'getLanPartySave', 'getLanPartyScores'];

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
