<?php
namespace Kanboard\Plugin\LanParty\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;

final class SharedBoard extends Base
{
    public const PROTOCOL = 'score/1';

    public function register(PeerDispatcher $dispatcher): void
    {
        $authorized = fn ($peer,$payload) => is_string($payload['game_id'] ?? null)
            && $this->game($peer,$payload['game_id']) !== null;
        $dispatcher->register('score.report',$authorized,fn ($peer,$payload) => $this->accept($peer,$payload));
        $dispatcher->registerRead('score.list',$authorized,fn ($peer,$payload) =>
            $this->validQuery($payload,$this->game($peer,$payload['game_id']))
                ? ['ok'=>true,'rows'=>$this->top($payload)] : ['error'=>'bad_request']);
    }

    private function game(string $peer, string $id): ?array
    {
        $slug = $this->lanpartyDirectory->resolve($peer,$id,self::PROTOCOL);
        $game = $slug ? $this->gameRegistry->get($slug) : null;
        return ($game['scoring']['shared'] ?? false) === true ? $game : null;
    }

    /** The operator enables a publisher game on each board by mapping score/1. */
    public function games(): array
    {
        $games = [];
        foreach ($this->lanpartyDirectory->active() as $peer) {
            foreach ($this->lanpartyDirectory->mappings($peer) as $slug=>$mapping) {
                $game = $this->gameRegistry->get($slug);
                if (($game['scoring']['shared'] ?? false) === true && in_array(self::PROTOCOL,$mapping['protocols'],true)) {
                    $id = $mapping['game_id'];
                    $games[$id]['game'] = $game;
                    $games[$id]['peers'][] = $peer;
                }
            }
        }
        return $games;
    }

    private function choice(int $user, string $game, bool $lock = false): ?array
    {
        $suffix = $lock ? $this->lanpartyPeers->lockClause() : '';
        return $this->lanpartyPeers->query('SELECT * FROM lanparty_score_choices WHERE user_id=? AND game_id=?'.$suffix,
            [$user,$game])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function options(int $user): array
    {
        $options = [];
        foreach ($this->games() as $id=>$entry) {
            $options[$id] = ['title'=>$entry['game']['title'],'peers'=>$entry['peers'],
                'enabled'=>!empty($this->choice($user,$id)['enabled'])];
        }
        return $options;
    }

    public function allow(int $user, string $game, bool $enable): bool
    {
        if (!isset($this->games()[$game])) {
            return false;
        }
        $store = $this->lanpartyPeers;
        return $store->transaction(function () use ($store,$user,$game,$enable) {
            $store->query('SELECT id FROM users WHERE id=?'.$store->lockClause(),[$user]);
            $choice = $this->choice($user,$game,true);
            if ($choice) {
                $store->query('UPDATE lanparty_score_choices SET enabled=? WHERE user_id=? AND game_id=?',
                    [(int) $enable,$user,$game]);
                if (!$enable) {
                    // The random prefix belongs to exactly one player and publisher game.
                    $store->query("DELETE FROM lanparty_outbox WHERE operation='score.report' AND operation_id LIKE ?",
                        [$choice['local_player'].'.%']);
                }
            } elseif ($enable) {
                $store->query('INSERT INTO lanparty_score_choices (user_id,game_id,local_player,enabled) VALUES (?,?,?,1)',
                    [$user,$game,bin2hex(random_bytes(16))]);
            }
            return true;
        });
    }

    public function withdraw(string $peer, string $game): void
    {
        $store = $this->lanpartyPeers;
        $store->transaction(function () use ($store,$peer,$game) {
            $store->lockPeer($peer);
            $store->query('DELETE FROM lanparty_score_verifiers WHERE issuer=? AND game_id=?',[$peer,$game]);
            $store->query("DELETE FROM lanparty_outbox WHERE operation='score.report' AND peer=?
                AND SUBSTR(operation_id,1,32) IN (SELECT local_player FROM lanparty_score_choices WHERE game_id=?)",
                [$peer,$game]);
        });
    }

    /** Called only for a newly inserted server score, inside ScoreService's transaction. */
    public function record(array $row, mixed $attestation = null): void
    {
        $origin = $this->lanpartyDirectory->origin;
        if (!$row['eligible'] || $row['trust'] !== 'server' || !PeerTransport::validOrigin($origin)) {
            return;
        }
        foreach ($this->games() as $id=>['game'=>$game,'peers'=>$peers]) {
            if ($game['slug'] !== $row['game_slug'] || $game['scoring']['ruleset'] !== $row['season']) {
                continue;
            }
            $choice = $this->choice($row['user_id'],$id,true);
            if (empty($choice['enabled'])) {
                continue;
            }
            $payload = [
                'game_id'=>$id,'ruleset'=>$row['season'],'mode'=>$row['mode'],'list'=>$row['list'],
                'run_ref'=>$row['run_ref'],'score'=>$row['score'],'finished_at'=>$row['created_at'],
                'name'=>$row['name_snapshot'],'local_player'=>$choice['local_player'],
                'eligible'=>true,'trust'=>'server','attestation'=>self::validProof($attestation)
                    && $attestation['game_id'] === $id ? $attestation : null,
            ];
            if (!$this->validRun($payload+['link_id'=>null],$game)) {
                continue;
            }
            $identity = null;
            $destinations = [];
            foreach ($peers as $peer) {
                $link = $this->lanpartyIdentity->active($peer,$row['user_id']);
                $identity ??= $link;
                $generation = $this->lanpartyDirectory->generation($peer);
                if ($generation) {
                    $destinations[] = [$peer,$generation,$link['link_id'] ?? null];
                }
            }
            // Local moderation can remove a run without removing its shared history.
            if (!$destinations || !$this->save($origin,$payload,$identity)['inserted']) {
                continue;
            }
            foreach ($destinations as [$peer,$generation,$linkId]) {
                $this->lanpartyOutbox->enqueue($peer,$generation,'score.report',
                    $payload+['link_id'=>$linkId],$choice['local_player'].'.'.bin2hex(random_bytes(15)),time());
            }
        }
    }

    private function accept(string $peer, array $payload): array
    {
        $game = $this->game($peer,$payload['game_id']);
        if (!$this->validRun($payload,$game)) {
            return ['error'=>'bad_request'];
        }
        $link = $payload['link_id'] === null ? null : $this->lanpartyIdentity->byLink($peer,$payload['link_id']);
        if ($payload['link_id'] !== null && !$link) {
            return ['error'=>'forbidden'];
        }
        $result = $this->save($peer,$payload,$link);
        unset($result['inserted']);
        return $result;
    }

    private function validBoard(array $board, ?array $game): bool
    {
        return $game && ($board['ruleset'] ?? null) === $game['scoring']['ruleset']
            && in_array($board['mode'] ?? null,array_column($game['scoring']['modes'],'id') ?: [''],true)
            && in_array($board['list'] ?? null,['humans','bots'],true);
    }

    private function validRun(array $run, ?array $game): bool
    {
        return count($run) === 13 && $this->validBoard($run,$game)
            && ($run['eligible'] ?? null) === true && ($run['trust'] ?? null) === 'server'
            && is_int($run['score'] ?? null) && $run['score'] <= $game['scoring']['max']
            && is_int($run['finished_at'] ?? null)
            && self::validText($run['run_ref'] ?? null,64) && self::validText($run['name'] ?? null,255)
            && is_string($run['local_player'] ?? null) && preg_match('/^[a-f0-9]{32}$/D',$run['local_player'])
            && array_key_exists('link_id',$run) && ($run['link_id'] === null || is_string($run['link_id']))
            && array_key_exists('attestation',$run) && ($run['attestation'] === null || self::validProof($run['attestation']));
    }

    private static function validProof(mixed $proof): bool
    {
        return is_array($proof) && count($proof) === 3
            && self::validText($proof['game_id'] ?? null,512)
            && self::validText($proof['ruleset'] ?? null,32)
            && self::validText($proof['evidence_ref'] ?? null,255);
    }

    private static function validText(mixed $value, int $limit): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $limit
            && !preg_match('/[\x00-\x1f]/',$value);
    }

    private function save(string $origin, array $run, ?array $link): array
    {
        $id = hash('sha256',json_encode([$origin,$run['game_id'],$run['run_ref']],JSON_THROW_ON_ERROR));
        if ($run['attestation']) {
            ksort($run['attestation']);
        }
        ksort($run);
        $hash = hash('sha256',json_encode($run,JSON_THROW_ON_ERROR));
        $prior = $this->lanpartyPeers->query('SELECT payload_hash FROM lanparty_shared_results WHERE id=?',[$id])->fetchColumn();
        $result = ['ok'=>true,'id'=>$id];
        if ($prior !== false) {
            return ['inserted'=>false] + ($prior === $hash ? $result : ['error'=>'conflict']);
        }
        // The dispatcher holds this peer's lock across the count and insert.
        $now = time();
        if ($origin !== $this->lanpartyDirectory->origin && (int) $this->lanpartyPeers->query(
            'SELECT COUNT(*) FROM lanparty_shared_results WHERE origin=? AND received_at>?',[$origin,$now-60]
        )->fetchColumn() >= 60) {
            return ['error'=>'rate_limited'];
        }
        $proof = $run['attestation'];
        $approval = $proof && $proof['game_id'] === $run['game_id'] && $proof['ruleset'] === $run['ruleset']
            ? $this->approval($origin,$run['game_id'],$run['ruleset']) : null;
        $this->lanpartyPeers->query('INSERT INTO lanparty_shared_results
            (id,payload_hash,origin,game_id,run_ref,home,player_id,name,ruleset,mode,list,score,finished_at,
             issuer,evidence_ref,attested_game,attested_ruleset,approval,received_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[
                $id,$hash,$origin,$run['game_id'],$run['run_ref'],$link['home'] ?? $origin,
                $link['player_id'] ?? $run['local_player'],$run['name'],$run['ruleset'],$run['mode'],
                $run['list'],$run['score'],$run['finished_at'],
                $proof ? $origin : null,$proof['evidence_ref'] ?? null,$proof['game_id'] ?? null,
                $proof['ruleset'] ?? null,$approval,$now,
            ]);
        return ['inserted'=>true] + $result;
    }

    public function approval(string $peer, string $game, string $ruleset): ?string
    {
        return $this->lanpartyPeers->query('SELECT v.approval FROM lanparty_score_verifiers v
            JOIN lanparty_peers p ON p.peer=v.issuer AND p.generation=v.generation
            WHERE p.approved=1 AND p.revoked=0 AND v.issuer=? AND v.game_id=? AND v.ruleset=?',
            [$peer,$game,$ruleset])->fetchColumn() ?: null;
    }

    public function setVerifier(string $peer, string $game, string $ruleset, bool $enable): void
    {
        $store = $this->lanpartyPeers;
        $store->transaction(function () use ($store,$peer,$game,$ruleset,$enable) {
            $state = $store->lockPeer($peer);
            if (!$state || ($this->game($peer,$game)['scoring']['ruleset'] ?? null) !== $ruleset) {
                throw new InvalidArgumentException();
            }
            if (!$enable) {
                $store->query('DELETE FROM lanparty_score_verifiers WHERE issuer=? AND game_id=? AND ruleset=?',
                    [$peer,$game,$ruleset]);
            } elseif (!$this->approval($peer,$game,$ruleset)) {
                $store->query('INSERT INTO lanparty_score_verifiers (approval,issuer,generation,game_id,ruleset)
                    VALUES (?,?,?,?,?)',[bin2hex(random_bytes(16)),$peer,$state['generation'],$game,$ruleset]);
            }
        });
    }

    /** Only a trusted local board check can call this. No peer operation accepts a badge. */
    public function verify(string $id, string $evidence): void
    {
        if (!self::validText($evidence,255)) {
            throw new InvalidArgumentException();
        }
        $this->lanpartyPeers->query('UPDATE lanparty_shared_results SET board_evidence=?
            WHERE id=? AND delisted=0 AND board_evidence IS NULL',[$evidence,$id]);
    }

    public function reportAbuse(string $id, int $user): void
    {
        $this->lanpartyPeers->query('UPDATE lanparty_shared_results SET reported_by=?
            WHERE id=? AND reported_by IS NULL AND delisted=0',[$user,$id]);
    }

    public function moderation(): array
    {
        return $this->lanpartyPeers->query('SELECT * FROM lanparty_shared_results WHERE delisted=0
            ORDER BY CASE WHEN reported_by IS NULL THEN 1 ELSE 0 END,received_at DESC,id LIMIT 50')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function delist(string $id): void
    {
        $this->lanpartyPeers->query('UPDATE lanparty_shared_results SET delisted=1 WHERE id=?',[$id]);
    }

    private function validQuery(array $board, ?array $game): bool
    {
        return $this->validBoard($board,$game) && (count($board) === 4
            || (count($board) === 6 && is_int($board['starts_at'] ?? null) && is_int($board['ends_at'] ?? null)
                && $board['starts_at'] < $board['ends_at']));
    }

    public function top(array $board, int $limit = 100): array
    {
        $game = $this->games()[$board['game_id'] ?? '']['game'] ?? null;
        if (!$this->validQuery($board,$game) || $limit <= 0) {
            return [];
        }
        return $this->rank($game,$board,$limit);
    }

    /**
     * A peer's own board, at most a few seconds old. Null when the peer is not asked or does not answer.
     * Its names, origins and checks are the peer's word. Show them as that, never as this host's.
     * Ranks are counted here and a row with any unexpected value is left out.
     */
    public function peerBoard(string $peer, array $board, int $limit): ?array
    {
        $game = is_string($board['game_id'] ?? null) ? $this->game($peer,$board['game_id']) : null;
        if (!$this->validQuery($board,$game)) {
            return null;
        }
        $rows = $this->lanpartyPeerReads->read($peer,$board,fn () => $this->askPeer($peer,$board,$game));
        return $rows === null ? null : array_slice($rows,0,$limit);
    }

    private function askPeer(string $peer, array $board, array $game): ?array
    {
        $reply = $this->lanpartyDirectory->request($peer,'score.list',$board);
        if (($reply['ok'] ?? false) !== true || !is_array($reply['rows'] ?? null)) {
            return null;
        }
        $rows = [];
        foreach ($reply['rows'] as $row) {
            if (count($rows) >= 100) {
                break;
            }
            if (is_array($row) && is_string($row['id'] ?? null) && preg_match('/^[a-f0-9]{64}$/D',$row['id'])
                && is_string($row['origin'] ?? null) && PeerTransport::validOrigin($row['origin'])
                && self::validText($row['name'] ?? null,255) && is_bool($row['verified'] ?? null)
                && is_int($row['score'] ?? null) && $row['score'] <= $game['scoring']['max']
                && is_int($row['finished_at'] ?? null)) {
                $rows[] = ['rank'=>count($rows)+1]
                    + array_intersect_key($row,array_flip(['id','origin','name','score','finished_at','verified']));
            }
        }
        return $rows;
    }

    public function standings(): array
    {
        $boards = [];
        foreach ($this->games() as $id=>['game'=>$game]) {
            $scoring = $game['scoring'];
            foreach ($scoring['modes'] ?: [['id'=>'','label'=>'']] as $mode) {
                foreach (['humans','bots'] as $list) {
                    $key = ['game_id'=>$id,'mode'=>$mode['id'],'list'=>$list,'ruleset'=>$scoring['ruleset']];
                    $boards[] = $key + ['title'=>$game['title'],'scoring'=>$scoring,'unit'=>$scoring['unit'],'label'=>$mode['label'],
                        'rows'=>$this->rank($game,$key,100)];
                }
            }
        }
        return $boards;
    }

    private function rank(array $game, array $board, int $limit): array
    {
        $params = [$board['game_id'],$board['ruleset'],$board['mode'],$board['list']];
        $window = '';
        if (isset($board['starts_at'])) {
            $window = ' AND r.finished_at>=? AND r.finished_at<?';
            array_push($params,$board['starts_at'],$board['ends_at']);
        }
        $order = $game['scoring']['order'] === 'low' ? 'ASC' : 'DESC';
        $runs = $this->lanpartyPeers->query('SELECT r.*,p.peer AS verifier FROM lanparty_shared_results r
            LEFT JOIN lanparty_score_verifiers v ON v.approval=r.approval
            LEFT JOIN lanparty_peers p ON p.peer=v.issuer AND p.generation=v.generation AND p.approved=1 AND p.revoked=0
            WHERE r.delisted=0 AND r.game_id=? AND r.ruleset=? AND r.mode=? AND r.list=?'.$window.'
            ORDER BY r.score '.$order.',r.finished_at,r.id',$params);
        $rows = [];
        $seen = [];
        while ($run = $runs->fetch(PDO::FETCH_ASSOC)) {
            $key = json_encode([$run['home'],$run['player_id'],$run['origin']],JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = [
                'rank'=>count($rows)+1,'id'=>$run['id'],'origin'=>$run['origin'],'name'=>$run['name'],
                'score'=>(int) $run['score'],'finished_at'=>(int) $run['finished_at'],
                'verified'=>$run['board_evidence'] !== null || $run['verifier'] !== null,
            ];
            if (count($rows) >= $limit) {
                break;
            }
        }
        return $rows;
    }
}
