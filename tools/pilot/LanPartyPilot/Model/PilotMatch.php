<?php
namespace Kanboard\Plugin\LanPartyPilot\Model;

use PDO;
use PDOStatement;

final class PilotMatch
{
    public function __construct(private readonly PDO $db)
    {
    }

    private function query(string $sql, array $args): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    public function admit(array $room, array $seat): bool
    {
        $id = $room['room_id'];
        $match = $seat['attempt'];
        $challenge = $this->query('SELECT seed,deadline FROM lanparty_pilot_challenges WHERE room_id=?',
            [$id])->fetch(PDO::FETCH_ASSOC);
        if ($challenge && $challenge['deadline'] <= time()) {
            return false;
        }
        $seed = $challenge['seed'] ?? $id;
        if (!$this->create($match,$room['slug'],$seed,['owner:'.$room['owner_id'],$match])) {
            return false;
        }
        $this->query('INSERT INTO lanparty_pilot_rounds (room_id,match_id,owner_id,game_id,finished_at,reported)
            VALUES (?,?,?,?,0,0)',[$id,$match,$room['owner_id'],$room['game_id']]);
        return true;
    }

    public function challenge(string $room, array $offer): void
    {
        $this->query('INSERT INTO lanparty_pilot_challenges (room_id,seed,deadline) VALUES (?,?,?)',
            [$room,$offer['seed'],$offer['deadline']]);
    }

    public function release(array $room, array $seat): void
    {
        $id = $room['room_id'];
        $this->query('DELETE FROM lanparty_pilot_messages WHERE match_id=?',[$id]);
        $this->query('DELETE FROM lanparty_pilot_consent WHERE match_id=?',[$id]);
        $this->query('DELETE FROM lanparty_pilot_rounds WHERE room_id=? AND match_id=? AND finished_at=0',[$id,$seat['attempt']]);
    }

    public function finish(array $room, array $result): bool
    {
        $match = $result['attempt'] ?? '';
        if (!$this->result($match,'owner:'.$room['owner_id'])) {
            return false;
        }
        return $this->query('UPDATE lanparty_pilot_rounds SET finished_at=? WHERE room_id=? AND match_id=? AND finished_at=0',
            [time(),$room['room_id'],$match])->rowCount() === 1;
    }

    public function completed(string $room): ?array
    {
        $row = $this->query('SELECT r.*,m.game_slug,m.roster,m.state_json FROM lanparty_pilot_rounds r
            JOIN lanparty_pilot_matches m ON m.match_id=r.match_id WHERE room_id=? AND finished_at>0',[$room])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return ['game'=>$row['game_slug'],'members'=>json_decode($row['roster'],true,8,JSON_THROW_ON_ERROR),
            'state'=>json_decode($row['state_json'],true,8,JSON_THROW_ON_ERROR)] + $row;
    }

    // Called after the room transaction commits. The run reference is stable across retries and reloads.
    public function publish(array $round, $container): void
    {
        if ($round['reported']) {
            return;
        }
        $owner = (int) $round['owner_id'];
        $result = $this->result($round['match_id'],'owner:'.$owner);
        if (!$result) {
            return;
        }
        $container['lanpartyScores']->record($round['game'],$owner,$result['score'],[
            'mode'=>'race','season'=>'1','run_ref'=>$result['run_ref'],'finished_at'=>(int) $round['finished_at'],
            'attestation'=>['game_id'=>$round['game_id'],'ruleset'=>'1','evidence_ref'=>$result['run_ref']],
        ]);
        $saves = new \Kanboard\Plugin\LanParty\Model\SaveModel($container);
        $previous = json_decode($saves->load($owner,$round['game']) ?? '{}',true);
        if (($previous['run'] ?? null) !== $result['run_ref'] && ($previous['finished_at'] ?? 0) <= $round['finished_at']) {
            $saves->save($owner,$round['game'],json_encode(['run'=>$result['run_ref'],'finished_at'=>(int) $round['finished_at'],
                'seed'=>$result['seed'],'score'=>$result['score'],'races'=>1+(int) ($previous['races'] ?? 0)], JSON_THROW_ON_ERROR));
        }
        $this->query('UPDATE lanparty_pilot_rounds SET reported=1 WHERE match_id=?',[$round['match_id']]);
    }

    public function create(string $id, string $slug, string $seed, array $roster): bool
    {
        if (!in_array($slug,['turn-race','direct-race'],true) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$id)
            || !preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D',$seed) || !array_is_list($roster) || count($roster) !== 2
            || $roster[0] === $roster[1] || !is_string($roster[0]) || !is_string($roster[1])
            || $roster[0] === '' || $roster[1] === '') {
            return false;
        }
        $start = ['turn'=>0,'positions'=>[0,0],'target'=>10 + ord(hash('sha256',$seed,true)[0]) % 5,'winner'=>null];
        try {
            $this->query('INSERT INTO lanparty_pilot_matches (match_id,game_slug,seed,roster,revision,state_json)
                VALUES (?,?,?,?,0,?)', [$id,$slug,$seed,json_encode($roster,JSON_THROW_ON_ERROR),json_encode($start,JSON_THROW_ON_ERROR)]);
            return true;
        } catch (\PDOException $e) {
            if (in_array($e->getCode(), ['23000','23505'], true)) {
                return false;
            }
            throw $e;
        }
    }

    private function member(string $id, string $player): ?array
    {
        $row = $this->query('SELECT * FROM lanparty_pilot_matches WHERE match_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $seat = array_search($player,json_decode($row['roster'],true,8,JSON_THROW_ON_ERROR),true);
        return $seat === false ? null : ['seat'=>$seat,'game'=>$row['game_slug'],'seed'=>$row['seed'],
            'state'=>json_decode($row['state_json'],true,8,JSON_THROW_ON_ERROR)];
    }

    public function state(string $id, string $player): ?array
    {
        return $this->member($id,$player)['state'] ?? null;
    }

    // Receiver acknowledges the turn delivered over the ordered game channel. Neither report alone scores.
    public function direct(string $id, string $player, int $turn, int $step): ?array
    {
        $member = $this->member($id,$player);
        if (!$member || $member['game'] !== 'direct-race' || $turn < 0 || $turn > $member['state']['turn']
            || $step < 1 || $step > 3 || ($member['state']['winner'] !== null && $turn === $member['state']['turn'])) {
            return null;
        }
        $key = [$id,$turn];
        $vote = 1 << $member['seat'];
        try {
            $this->query('INSERT INTO lanparty_pilot_proposals (match_id,turn_no,step_size,votes) VALUES (?,?,?,?)',
                [...$key,$step,$vote]);
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['23000','23505'], true)) {
                throw $e;
            }
            $this->query('UPDATE lanparty_pilot_proposals SET votes=votes | ?
                WHERE match_id=? AND turn_no=? AND step_size=?',[$vote,...$key,$step]);
        }
        $votes = $this->query('SELECT votes FROM lanparty_pilot_proposals
            WHERE match_id=? AND turn_no=? AND step_size=?',[...$key,$step])->fetchColumn();
        if ($votes === false) {
            return null;
        }
        if ((int) $votes !== 3) {
            return $member['state'];
        }
        $roster = $this->query('SELECT roster FROM lanparty_pilot_matches WHERE match_id=?',[$id])->fetchColumn();
        $actor = json_decode($roster,true,8,JSON_THROW_ON_ERROR)[$turn % 2];
        return $this->move($id,$actor,$turn,$step) ?? $this->state($id,$player);
    }

    public function move(string $id, string $player, int $turn, int $step): ?array
    {
        $member = $this->member($id,$player);
        if (!$member || $turn < 0 || $turn > 27 || $turn % 2 !== $member['seat'] || $step < 1 || $step > 3) {
            return null;
        }
        $state = $member['state'];
        if ($turn < $state['turn']) {
            $saved = $this->query('SELECT state_json FROM lanparty_pilot_turns
                WHERE match_id=? AND turn_no=? AND seat=? AND step_size=?',[$id,$turn,$member['seat'],$step])->fetchColumn();
            return $saved ? json_decode($saved,true,8,JSON_THROW_ON_ERROR) : null;
        }
        if ($state['winner'] !== null || $turn !== $state['turn']) {
            return null;
        }
        $seat = $member['seat'];
        $state['turn']++;
        $state['positions'][$seat] += $step;
        if ($state['positions'][$seat] >= $state['target']) {
            $state['winner'] = $seat;
        }
        $encoded = json_encode($state,JSON_THROW_ON_ERROR);
        $this->db->beginTransaction();
        try {
            if (!$this->query('UPDATE lanparty_pilot_matches SET state_json=?,revision=revision+1
                WHERE match_id=? AND revision=?',[$encoded,$id,$turn])->rowCount()) {
                $this->db->rollBack();
                return null;
            }
            $this->query('INSERT INTO lanparty_pilot_turns (match_id,turn_no,seat,step_size,state_json)
                VALUES (?,?,?,?,?)',[$id,$turn,$seat,$step,$encoded]);
            $this->db->commit();
            return $state;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function result(string $id, string $player): ?array
    {
        $member = $this->member($id,$player);
        if (!$member || $member['state']['winner'] === null) {
            return null;
        }
        return [
            'run_ref'=>hash('sha256', $id.'|'.$member['seat']),
            'game'=>$member['game'], 'seed'=>$member['seed'],
            'score'=>$member['state']['winner'] === $member['seat'] ? 1000 : 900,
        ];
    }
}
