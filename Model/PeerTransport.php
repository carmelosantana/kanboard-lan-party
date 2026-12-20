<?php
namespace Kanboard\Plugin\LanParty\Model;

use JsonException;

final class PeerTransport
{
    private const LOCAL_SUFFIXES = ['.local', '.internal', '.localdomain', '.home.arpa'];

    private const NON_PUBLIC_CIDRS = [
        // IPv4 special-purpose ranges (RFC 6890 / IANA)
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
        '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
        // IPv6 special-purpose ranges (RFC 6890 / IANA; ::ffff:0:0/96 is unwrapped to IPv4 first)
        '::/96', '::ffff:0:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48',
        '100::/64', '2001::/32', '2001:2::/48', '2001:10::/28', '2001:20::/28',
        '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    public function __construct(
        private readonly string $origin,
        private readonly ?\Closure $deliver = null,
        private readonly ?\Closure $resolve = null,
    ) {
    }

    public static function isPermittedIp(string $ip, ?string $allowedCidrs = null): bool
    {
        $packed = self::normalizeIp($ip);
        if ($packed === null) {
            return false;
        }
        $nonPublic = false;
        foreach (self::NON_PUBLIC_CIDRS as $cidr) {
            $parsed = self::parseCidr($cidr, false);
            if ($parsed !== null && self::matchesCidr($packed, $parsed[0], $parsed[1])) {
                $nonPublic = true;
                break;
            }
        }
        if (!$nonPublic) {
            return true;
        }
        foreach (self::parseAllowedCidrs($allowedCidrs) as [$net, $prefix]) {
            if (self::matchesCidr($packed, $net, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function matchesCidr(string $ip, string $net, int $prefix): bool
    {
        if (strlen($ip) !== strlen($net)) {
            return false;
        }
        $fullBytes = intdiv($prefix, 8);
        if ($fullBytes > 0 && substr($ip, 0, $fullBytes) !== substr($net, 0, $fullBytes)) {
            return false;
        }
        $remBits = $prefix % 8;
        if ($remBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        return (ord($ip[$fullBytes]) & $mask) === (ord($net[$fullBytes]) & $mask);
    }

    public static function validOrigin(string $origin, ?string $allowedCidrs = null): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);
        if (strlen($origin) > 255 || !is_string($host) || $host !== strtolower($host)
            || str_ends_with($host, '.') || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $port === false || $port === 443 || $port === 0
            || $origin !== 'https://'.$host.($port === null ? '' : ':'.$port)) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || !str_contains($host, '.')) {
            return false;
        }
        $tld = substr($host, strrpos($host, '.') + 1);
        if (!preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', $tld)) {
            return false;
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }
        if (self::parseAllowedCidrs($allowedCidrs) === []) {
            foreach (self::LOCAL_SUFFIXES as $suffix) {
                if (str_ends_with($host, $suffix)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * @return list<array{0:string,1:int}>
     */
    private static function parseAllowedCidrs(?string $raw): array
    {
        $spec = $raw ?? (string) getenv('LANPARTY_ALLOWED_PEER_CIDRS');
        if (trim($spec) === '') {
            return [];
        }
        $ranges = [];
        foreach (explode(',', $spec) as $entry) {
            $cidr = self::parseCidr(trim($entry), true);
            if ($cidr !== null) {
                $ranges[] = $cidr;
            }
        }
        return $ranges;
    }

    /**
     * @return array{0:string,1:int}|null
     */
    private static function parseCidr(string $entry, bool $enforceMinPrefix): ?array
    {
        if ($entry === '') {
            return null;
        }
        $parts = explode('/', $entry);
        if (count($parts) > 2) {
            return null;
        }
        $packed = self::normalizeIp($parts[0]);
        if ($packed === null) {
            return null;
        }
        $bits = strlen($packed) * 8;
        if (count($parts) === 1) {
            return [$packed, $bits];
        }
        if (!preg_match('/^(?:0|[1-9][0-9]{0,2})$/', $parts[1])) {
            return null;
        }
        $prefix = (int) $parts[1];
        $minPrefix = $enforceMinPrefix ? ($bits === 32 ? 8 : 7) : 0;
        if ($prefix < $minPrefix || $prefix > $bits) {
            return null;
        }
        return [$packed, $prefix];
    }

    private static function normalizeIp(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
            return substr($packed, 12);
        }
        return $packed;
    }

    public static function resolvePin(string $origin, ?\Closure $resolver = null, ?string $allowedCidrs = null): ?string
    {
        if (!self::validOrigin($origin, $allowedCidrs)) {
            return null;
        }
        $host = (string) parse_url($origin, PHP_URL_HOST);
        $port = (int) (parse_url($origin, PHP_URL_PORT) ?? 443);
        $ips = $resolver ? $resolver($host) : self::resolveHost($host);
        if (!is_array($ips) || $ips === []) {
            return null;
        }
        $pinned = [];
        foreach ($ips as $ip) {
            if (!is_string($ip) || !self::isPermittedIp($ip, $allowedCidrs)) {
                return null;
            }
            $packed = self::normalizeIp($ip);
            $canonical = $packed === null ? false : inet_ntop($packed);
            if ($canonical === false) {
                return null;
            }
            $entry = str_contains($canonical, ':') ? '['.$canonical.']' : $canonical;
            $pinned[$entry] = true;
        }
        return $host.':'.$port.':'.implode(',', array_keys($pinned));
    }

    /**
     * @return list<string>
     */
    private static function resolveHost(string $host): array
    {
        $ips = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = @dns_get_record($host, $type);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record[$field]) && is_string($record[$field])) {
                        $ips[] = $record[$field];
                    }
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }
        return $ips;
    }

    public function exchange(array $row): array
    {
        $cert = getenv('LANPARTY_CLIENT_CERT');
        $key = getenv('LANPARTY_CLIENT_KEY');
        if (!self::validOrigin($this->origin)
            || !self::validOrigin($row['peer'])) {
            return ['error'=>'unavailable'];
        }
        try {
            $body = json_encode([
                'version'=>1, 'sender'=>$this->origin, 'recipient'=>$row['peer'], 'generation'=>$row['generation'],
                'operation'=>$row['operation'], 'operation_id'=>$row['operation_id'], 'nonce'=>bin2hex(random_bytes(24)),
                'expires_at'=>time()+60, 'payload'=>(object) json_decode($row['payload'], false, 64, JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR);
            if (strlen($body) > PeerDispatcher::MAX_BYTES) {
                return ['error'=>'too_large'];
            }
            if ($this->deliver) {
                if ($this->resolve !== null && self::resolvePin($row['peer'], $this->resolve) === null) {
                    return ['error'=>'unavailable'];
                }
                return ($this->deliver)($row['peer'], $body);
            }
            if (!$cert || !$key || !function_exists('curl_init')) {
                return ['error'=>'unavailable'];
            }
            $pin = self::resolvePin($row['peer'], $this->resolve);
            if ($pin === null) {
                return ['error'=>'unavailable'];
            }
            $response = '';
            $client = curl_init($row['peer'].'/lanparty/federation/v1/exchange');
            if ($client === false) {
                return ['error'=>'unavailable'];
            }
            $options = [
                CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>5,
                CURLOPT_PROXY=>'', CURLOPT_NOPROXY=>'*', CURLOPT_NETRC=>CURL_NETRC_IGNORED,
                CURLOPT_RESOLVE=>[$pin],
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSLCERT=>$cert, CURLOPT_SSLKEY=>$key,
                CURLOPT_WRITEFUNCTION=>static function ($client, $chunk) use (&$response) {
                    if (strlen($response) + strlen($chunk) > PeerDispatcher::MAX_BYTES) {
                        return 0;
                    }
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'https';
                $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
            } else {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
                $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            if (!curl_setopt_array($client, $options) || !curl_exec($client)) {
                return ['error'=>'unavailable'];
            }
            $status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
            if ($status !== 200) {
                return ['error'=>match ($status) {
                    400 => 'bad_request', 403 => 'forbidden', 413 => 'too_large', 409 => 'conflict', default => 'unavailable',
                }];
            }
            $reply = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
            return is_array($reply) && ($reply['ok'] ?? false) === true ? $reply : ['error'=>'unavailable'];
        } catch (JsonException) {
            return ['error'=>'unavailable'];
        }
    }
}
