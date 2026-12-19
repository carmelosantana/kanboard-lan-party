<?php
namespace Kanboard\Plugin\LanParty\Model;

use JsonException;

final class PeerTransport
{
    public function __construct(private readonly string $origin)
    {
    }

    public static function validOrigin(string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);
        return strlen($origin) <= 255 && is_string($host) && $host === strtolower($host)
            && !str_ends_with($host, '.') && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && $port !== false && $port !== 443 && $port !== 0
            && $origin === 'https://'.$host.($port === null ? '' : ':'.$port);
    }

    public function send(array $row): bool
    {
        $cert = getenv('LANPARTY_CLIENT_CERT');
        $key = getenv('LANPARTY_CLIENT_KEY');
        if (!$cert || !$key || !function_exists('curl_init') || !self::validOrigin($this->origin)
            || !self::validOrigin($row['peer'])) {
            return false;
        }
        try {
            $body = json_encode([
                'version'=>1, 'sender'=>$this->origin, 'recipient'=>$row['peer'], 'generation'=>$row['generation'],
                'operation'=>$row['operation'], 'operation_id'=>$row['operation_id'], 'nonce'=>bin2hex(random_bytes(24)),
                'expires_at'=>time()+60, 'payload'=>json_decode($row['payload'], false, 64, JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR);
            if (strlen($body) > PeerDispatcher::MAX_BYTES) {
                return false;
            }
            $response = '';
            $client = curl_init($row['peer'].'/lanparty/federation/v1/exchange');
            curl_setopt_array($client, [
                CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>5,
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSLCERT=>$cert, CURLOPT_SSLKEY=>$key,
                CURLOPT_WRITEFUNCTION=>static function ($client, $chunk) use (&$response) {
                    if (strlen($response) + strlen($chunk) > PeerDispatcher::MAX_BYTES) {
                        return 0;
                    }
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (!curl_exec($client) || curl_getinfo($client, CURLINFO_RESPONSE_CODE) !== 200) {
                return false;
            }
            $reply = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
            return ($reply['ok'] ?? false) === true;
        } catch (JsonException) {
            return false;
        }
    }
}
