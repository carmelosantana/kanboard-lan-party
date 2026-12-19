<?php
namespace Kanboard\Plugin\LanParty\Model;

use PDO;

final class SaveSync
{
    public function __construct(
        private readonly PeerStore $store,
        private readonly PeerDirectory $directory,
        private readonly IdentityLink $identity,
    ) {
    }

    // Called inside the existing transaction, including when a game saves offline.
    public static function replace(PeerStore $store, int $user, string $slug, string $json, ?int $savedAt = null): array
    {
        SaveModel::validate($slug, $json);
        $store->query('SELECT id FROM users WHERE id=?'.$store->lockClause(), [$user]);
        $key = [$user,$slug];
        $time = $savedAt ?? time();
        $rev = bin2hex(random_bytes(16));
        $store->query('DELETE FROM lanparty_saves WHERE user_id=? AND game_slug=?', $key);
        $store->query('INSERT INTO lanparty_saves (user_id,game_slug,data,updated_at) VALUES (?,?,?,?)', [...$key,$json,$time]);
        $store->query('DELETE FROM lanparty_save_versions WHERE user_id=? AND game_slug=?', $key);
        $store->query('INSERT INTO lanparty_save_versions (user_id,game_slug,revision) VALUES (?,?,?)', [...$key,$rev]);
        return ['revision'=>$rev,'updated_at'=>$time];
    }

    private function snapshot(int $user, string $slug, bool $lock = false): array
    {
        $suffix = $lock ? $this->store->lockClause() : '';
        $key = [$user,$slug];
        if ($lock) {
            // Serialize first writes as well as replacements across all of this player's paired hosts.
            $this->store->query('SELECT id FROM users WHERE id=?'.$suffix, [$user]);
        }
        $row = $this->store->query('SELECT data,updated_at FROM lanparty_saves WHERE user_id=? AND game_slug=?'.$suffix,
            $key)->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['revision'=>'0','updated_at'=>0,'data'=>null];
        }
        $rev = $this->store->query('SELECT revision FROM lanparty_save_versions WHERE user_id=? AND game_slug=?'.$suffix,
            $key)->fetchColumn();
        return ['revision'=>$rev ?: hash('sha256', $row['data']), 'updated_at'=>(int) $row['updated_at'], 'data'=>$row['data']];
    }

    private function scope(string $peer, int $user, string $slug, bool $requireGrant = true): ?array
    {
        $link = $this->identity->active($peer, $user);
        $mapping = $this->directory->mappings($peer)[$slug] ?? null;
        $formats = preg_grep('~^save/[1-9][0-9]{0,8}$~D', $mapping['protocols'] ?? []);
        if (!$link || count($formats) !== 1) {
            return null;
        }
        $game = $mapping['game_id'];
        if ($requireGrant && !$this->identity->granted($peer,$user,$link['link_id'],'save',$game)) {
            return null;
        }
        return ['link_id'=>$link['link_id'], 'game_id'=>$game, 'format'=>reset($formats), 'home'=>$link['home']];
    }

    public function options(int $user, string $slug): array
    {
        $options = [];
        foreach ($this->directory->active() as $peer) {
            if ($scope = $this->scope($peer,$user,$slug,false)) {
                $options[$peer] = $scope + ['enabled'=>$this->scope($peer,$user,$slug) !== null];
            }
        }
        return $options;
    }

    public function allow(string $peer, int $user, string $slug, bool $enable, ?array $expected = null): bool
    {
        $scope = $this->scope($peer,$user,$slug,false);
        if ($expected && $scope !== array_diff_key($expected, ['enabled'=>true])) {
            return false;
        }
        return $scope && $this->identity->setGrant($peer,$user,$scope['link_id'],'save',$scope['game_id'],$enable);
    }

    private function target(string $peer, array $payload): ?array
    {
        if (!is_string($payload['link_id'] ?? null) || !is_string($payload['game_id'] ?? null)
            || !is_string($payload['format'] ?? null)) {
            return null;
        }
        $user = (int) ($this->identity->byLink($peer,$payload['link_id'])['user_id'] ?? 0);
        $slug = $this->directory->resolve($peer,$payload['game_id'],$payload['format']);
        if (!$user || !$slug) {
            return null;
        }
        $scope = $this->scope($peer,$user,$slug);
        return $scope && $scope['format'] === $payload['format'] && $scope['home'] === $this->directory->origin && $payload['link_id'] === $scope['link_id']
            ? [$user,$slug] : null;
    }

    public function register(PeerDispatcher $dispatcher): void
    {
        $authorized = fn ($peer,$p) => $this->target($peer,$p) !== null;
        $dispatcher->registerRead('save.read', $authorized, function ($peer,$p) {
            [$user,$slug] = $this->target($peer,$p);
            return ['ok'=>true,'format'=>$p['format']] + $this->snapshot($user,$slug,true);
        });
        $dispatcher->register('save.write', $authorized, function ($peer,$p) {
            [$user,$slug] = $this->target($peer,$p);
            $data = $p['data'] ?? null;
            if (is_string($data) && strlen($data) > SaveModel::MAX_BYTES) {
                return ['error'=>'too_large'];
            }
            if (!is_string($data) || !json_validate($data) || (isset($p['updated_at'])
                && (!is_int($p['updated_at']) || $p['updated_at'] < 0 || $p['updated_at'] > time()+120))) {
                return ['error'=>'bad_request'];
            }
            if ($this->snapshot($user,$slug,true)['revision'] !== ($p['base_revision'] ?? null)) {
                return ['error'=>'conflict'];
            }
            return ['ok'=>true] + self::replace($this->store,$user,$slug,$data,$p['updated_at'] ?? null);
        });
    }

    private function cursor(array $scope, string $slug): array
    {
        return $this->store->query('SELECT local_revision,home_revision FROM lanparty_save_cursors
            WHERE link_id=? AND game_id=? AND game_slug=?', [$scope['link_id'],$scope['game_id'],$slug])->fetch(PDO::FETCH_ASSOC)
            ?: ['local_revision'=>'0','home_revision'=>'0'];
    }

    public function sync(string $peer, int $user, string $slug, string $keep = '', string $choice = ''): array
    {
        $scope = $this->scope($peer,$user,$slug);
        if (!$scope || $scope['home'] !== $peer) {
            return ['error'=>'forbidden'];
        }
        // Serialize decisions across tabs without holding a database transaction during HTTP.
        $key = [$scope['link_id'],$scope['game_id']];
        $lease = bin2hex(random_bytes(16));
        $claimed = $this->store->transaction(function () use ($peer,$user,$slug,$scope,$key,$lease) {
            $this->store->lockPeer($peer);
            if ($this->scope($peer,$user,$slug) !== $scope) {
                return false;
            }
            $this->store->query('DELETE FROM lanparty_save_leases WHERE link_id=? AND game_id=? AND expires_at<=?',
                [...$key,time()]);
            if ($this->store->query('SELECT 1 FROM lanparty_save_leases WHERE link_id=? AND game_id=?', $key)->fetchColumn()) {
                return false;
            }
            $this->store->query('INSERT INTO lanparty_save_leases (link_id,game_id,lease_id,expires_at) VALUES (?,?,?,?)',
                [...$key,$lease,time()+30]);
            return true;
        });
        if (!$claimed) {
            return ['error'=>'conflict'];
        }
        try {
            return $this->transfer($peer,$user,$slug,$keep,$choice,$scope,$lease);
        } finally {
            $this->store->query('DELETE FROM lanparty_save_leases WHERE link_id=? AND game_id=? AND lease_id=?', [...$key,$lease]);
        }
    }

    private function ownsLease(array $scope, string $lease): bool
    {
        return (bool) $this->store->query('SELECT 1 FROM lanparty_save_leases
            WHERE link_id=? AND game_id=? AND lease_id=? AND expires_at>?',
            [$scope['link_id'],$scope['game_id'],$lease,time()])->fetchColumn();
    }

    private function transfer(string $peer, int $user, string $slug, string $keep, string $choice, array $scope, string $lease): array
    {
        $payload = array_diff_key($scope, ['home'=>true]);
        $cursor = $this->cursor($scope,$slug);
        $local = $this->store->transaction(fn () => $this->snapshot($user,$slug,true));
        $home = $this->directory->request($peer,'save.read',$payload);
        if (isset($home['error'])) {
            return $home;
        }
        if (($home['format'] ?? null) !== $scope['format'] || !is_int($home['updated_at'] ?? null)
            || $home['updated_at'] < 0 || $home['updated_at'] > time()+120
            || !self::validRevision($home['revision'] ?? null) || !array_key_exists('data',$home)
            || ($home['revision'] === '0' ? $home['data'] !== null :
                (!is_string($home['data']) || strlen($home['data']) > SaveModel::MAX_BYTES || !json_validate($home['data'])))) {
            return ['error'=>'bad_request'];
        }
        $token = hash('sha256', json_encode([$scope,$local['revision'],$home['revision'],$cursor], JSON_THROW_ON_ERROR));
        $dirty = $local['revision'] !== $cursor['local_revision'];
        $diverged = $dirty && $home['revision'] !== $cursor['home_revision'] && $local['data'] !== $home['data'];
        if (($diverged && !in_array($keep,['home','local'],true)) || ($keep !== '' && (!$diverged || $choice !== $token))) {
            return ['error'=>'conflict','choice'=>$token,'local'=>$local['updated_at'],'home'=>$home['updated_at']];
        }
        $push = $dirty && $keep !== 'home' && $local['data'] !== $home['data'];
        if ($push) {
            if (!$this->ownsLease($scope,$lease) || $this->scope($peer,$user,$slug) !== $scope || $this->snapshot($user,$slug)['revision'] !== $local['revision']) {
                return ['error'=>'conflict'];
            }
            $written = $this->directory->request($peer,'save.write',$payload+[
                'data'=>$local['data'],'updated_at'=>$local['updated_at'],'base_revision'=>$home['revision'],
            ]);
            if (!self::validRevision($written['revision'] ?? null) || $written['revision'] === '0') {
                return ['error'=>$written['error'] ?? 'bad_request'];
            }
            $home['revision'] = $written['revision'];
        }
        return $this->store->transaction(function () use ($peer,$user,$slug,$scope,$cursor,$local,$home,$push,$lease) {
            $this->store->lockPeer($peer);
            if (!$this->ownsLease($scope,$lease) || $this->scope($peer,$user,$slug) !== $scope || $this->cursor($scope,$slug) !== $cursor
                || $this->snapshot($user,$slug,true)['revision'] !== $local['revision']) {
                return ['error'=>'conflict'];
            }
            if (!$push && $local['data'] !== $home['data'] && $home['data'] !== null) {
                $local = self::replace($this->store,$user,$slug,$home['data'],$home['updated_at']);
            }
            $key = [$scope['link_id'],$scope['game_id']];
            $this->store->query('DELETE FROM lanparty_save_cursors WHERE link_id=? AND game_id=?', $key);
            $this->store->query('INSERT INTO lanparty_save_cursors (link_id,game_id,game_slug,local_revision,home_revision)
                VALUES (?,?,?,?,?)', [...$key,$slug,$local['revision'],$home['revision']]);
            return ['ok'=>true];
        });
    }

    private static function validRevision(mixed $revision): bool
    {
        return is_string($revision) && preg_match('/^(0|[a-f0-9]{32}|[a-f0-9]{64})$/D', $revision);
    }
}
