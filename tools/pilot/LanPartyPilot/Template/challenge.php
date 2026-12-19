<h2><?= $this->text->e($copy[$slug === 'turn-race' ? 'pilot.turn.title' : 'pilot.direct.title']) ?></h2>
<p><?= $this->text->e($offer['level'].' · '.$offer['seed'].' · '.gmdate('c',$offer['deadline'])) ?></p>
<form method="post" action="<?= $this->url->href('PilotMatchController',$slug === 'turn-race' ? 'turn' : 'direct',['plugin'=>'LanPartyPilot']) ?>">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="invite" value="<?= $this->text->e($invite) ?>">
    <button class="btn btn-blue"><?= $this->text->e($copy['rooms.action.create']) ?></button>
</form>
