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

    public function create(string $id, string $slug, string $seed, array $roster): bool
    {
        if (!in_array($slug,['turn-race','direct-race'],true) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$id)
            || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$seed) || !array_is_list($roster) || count($roster) !== 2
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
