<?php
namespace Kanboard\Plugin\LanPartyPilot\Model;

use Closure;
use PDO;
use PDOStatement;

final class PilotSignaling
{
    public function __construct(
        private readonly PDO $db,
        private readonly Closure $roster,
        private readonly Closure $release,
        private readonly ?Closure $clock = null,
    ) {
    }

    // No third-party service by default. An invalid operator setting disables direct play.
    public static function stun(string $url): ?string
    {
        if ($url === '') {
            return '';
        }
        if (!preg_match('~^stun:([a-zA-Z0-9.-]+):([1-9][0-9]{0,4})$~D',$url,$parts)
            || !filter_var($parts[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || (int) $parts[2] > 65535) {
            return null;
        }
        return $url;
    }

    private function query(string $sql, array $args): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    public function open(string $id, string $player): ?array
    {
        return $this->act($id,$player,null,'open');
    }

    public function status(string $id, string $player, string $attempt): ?array
    {
        return $this->act($id,$player,$attempt,'status');
    }

    public function vote(string $id, string $player, string $attempt, string $answer): ?array
    {
        return in_array($answer,['accept','decline','withdraw'],true)
            ? $this->act($id,$player,$attempt,$answer) : null;
    }

    public function send(string $id, string $player, string $attempt, array $message): bool
    {
        return ($this->act($id,$player,$attempt,'send',$message)['sent'] ?? false) === true;
    }

    public function receive(string $id, string $player, string $attempt): ?array
    {
        return $this->act($id,$player,$attempt,'receive')['message'] ?? null;
    }

    private function act(string $id, string $player, ?string $attempt, string $action, array $message = []): ?array
    {
        $release = [];
        $this->db->beginTransaction();
        try {
            $status = $this->locked($id,$player,$attempt,$action,$message,$release);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        foreach ($release as $member) {
            ($this->release)($id,$member);
        }
        return $status;
    }

    private function locked(string $id, string $player, ?string $attempt, string $action, array $message, array &$release): ?array
    {
        $now = $this->clock ? ($this->clock)() : time();
        $this->query('DELETE FROM lanparty_pilot_messages WHERE expires_at<=?',[$now]);
        $roster = ($this->roster)($id);
        if (($roster['game'] ?? '') !== 'direct-race' || !is_int($roster['revision'] ?? null)
            || !is_array($roster['members'] ?? null) || !array_is_list($roster['members'])
            || count(array_unique($roster['members'])) !== 2 || count($roster['members']) !== 2) {
            return null;
        }
        $seat = array_search($player,$roster['members'],true);
        if ($seat === false) {
            return null;
        }
        $fingerprint = hash('sha256',json_encode([$roster['revision'],$roster['members']],JSON_THROW_ON_ERROR));
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $row = $this->query('SELECT * FROM lanparty_pilot_consent WHERE match_id=?'.$lock,[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['roster_hash'] !== $fingerprint) {
            if ($action !== 'open') {
                return null;
            }
            $this->query('DELETE FROM lanparty_pilot_messages WHERE match_id=?', [$id]);
            $this->query('DELETE FROM lanparty_pilot_consent WHERE match_id=?',[$id]);
            $row = ['attempt'=>bin2hex(random_bytes(16)),'expires_at'=>$now+60,'votes'=>0,'closed'=>''];
            $this->query("INSERT INTO lanparty_pilot_consent (match_id,attempt,roster_hash,expires_at,votes,closed)
                VALUES (?,?,?,?,0,'')",[$id,$row['attempt'],$fingerprint,$row['expires_at']]);
        }
        if (($attempt !== null && $attempt !== $row['attempt']) ||
            ($row['closed'] !== '' && !in_array($action,['status','open'],true))) {
            return null;
        }
        $votes = (int) $row['votes'];
        $closed = $row['closed'];
        if ($closed === '') {
            if ($votes !== 3 && $now >= $row['expires_at']) {
                $closed = 'timeout';
                $release = $roster['members'];
            } elseif ($action === 'decline' || $action === 'withdraw') {
                $closed = $action;
                $release = [$player];
            } elseif ($action === 'accept') {
                $votes |= 1 << $seat;
            }
            if ($closed !== '') {
                $votes = 0;
                $this->query('DELETE FROM lanparty_pilot_messages WHERE match_id=?',[$id]);
            }
            if ($votes !== (int) $row['votes'] || $closed !== '') {
                $this->query('UPDATE lanparty_pilot_consent SET votes=?,closed=? WHERE match_id=?', [$votes,$closed,$id]);
            }
        }
        $status = ['attempt'=>$row['attempt'],'revision'=>$roster['revision'],'seat'=>$seat,
            'votes'=>$votes === 3 ? 2 : (int) ($votes !== 0),'authorized'=>$votes === 3 && $closed === '',
            'closed'=>$closed ?: null];
        if (!$status['authorized'] || !in_array($action,['send','receive'],true)) {
            return $status;
        }
        // One complete SDP per member (non-trickle ICE), retained briefly within the game only.
        $key = [$id,$attempt,$action === 'send' ? $seat : 1-$seat];
        $old = $this->query('SELECT payload FROM lanparty_pilot_messages WHERE match_id=? AND attempt=? AND seat=? AND sequence_no=0',
            $key)->fetchColumn();
        if ($action === 'receive') {
            return ['message'=>$old ? json_decode($old,true,8,JSON_THROW_ON_ERROR) : null];
        }
        if (($message['type'] ?? null) !== ($seat === 0 ? 'offer' : 'answer') || count($message) !== 2
            || !is_string($message['sdp'] ?? null) || $message['sdp'] === '') {
            return null;
        }
        $json = json_encode($message,JSON_THROW_ON_ERROR);
        if (strlen($json) > 32768 || $old) {
            return ['sent'=>$old === $json];
        }
        $this->query('INSERT INTO lanparty_pilot_messages (match_id,attempt,seat,sequence_no,payload,expires_at)
            VALUES (?,?,?,0,?,?)',[...$key,$json,$now+60]);
        return ['sent'=>true];
    }
}
