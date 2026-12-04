<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/**
 * A plain HTTP/1.0 request over a non-blocking socket, for long requests to a local server (the setup wizard's pages
 * can take minutes): a connect timeout, an overall timeout, and a heartbeat while it waits, so nothing hangs
 * silently. HTTP/1.0 means no chunked bodies and the server closes the connection at the end. http:// only.
 */
final class RawHttp
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:list<string>,body:string}
     */
    public static function request(string $method, string $url, array $headers = [], string $body = '', float $timeout = 900.0, float $connectTimeout = 10.0): array
    {
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'http' || !isset($p['host'])) {
            throw new \InvalidArgumentException("Not an http:// URL: $url");
        }
        $host = $p['host'];
        $port = (int) ($p['port'] ?? 80);
        $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
        $sock = @stream_socket_client("tcp://$host:$port", $errno, $errstr, $connectTimeout);
        if ($sock === false) {
            throw new \RuntimeException("Cannot connect to $host:$port ($errstr)");
        }
        try {
            $req = "$method $path HTTP/1.0\r\nHost: $host:$port\r\nConnection: close\r\n";
            foreach ($headers as $k => $v) {
                $req .= "$k: $v\r\n";
            }
            if ($body !== '' || $method === 'POST') {
                $req .= 'Content-Length: ' . strlen($body) . "\r\n";
            }
            $req .= "\r\n" . $body;
            stream_set_blocking($sock, false);
            $deadline = microtime(true) + $timeout;
            while ($req !== '') {
                $w = [$sock];
                $r = $e = null;
                if (@stream_select($r, $w, $e, 0, 200000) > 0) {
                    $n = @fwrite($sock, $req);
                    if ($n === false) {
                        throw new \RuntimeException("Cannot send the request to $url");
                    }
                    $req = (string) substr($req, $n);
                }
                self::check($deadline, $url, $timeout);
            }
            $raw = '';
            while (true) {
                $r = [$sock];
                $w = $e = null;
                if (@stream_select($r, $w, $e, 0, 200000) > 0) {
                    $chunk = fread($sock, 65536);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($sock)) {
                            break;
                        }
                    } else {
                        $raw .= $chunk;
                    }
                }
                if (feof($sock)) {
                    break;
                }
                self::check($deadline, $url, $timeout);
            }
        } finally {
            fclose($sock);
        }
        $split = strpos($raw, "\r\n\r\n");
        if ($split === false) {
            throw new \RuntimeException("No HTTP answer from $url");
        }
        $head = explode("\r\n", substr($raw, 0, $split));
        $status = preg_match('#^HTTP/\d(\.\d)?\s+(\d{3})#', $head[0], $m) ? (int) $m[2] : 0;
        return ['status' => $status, 'headers' => array_slice($head, 1), 'body' => substr($raw, $split + 4)];
    }

    private static function check(float $deadline, string $url, float $timeout): void
    {
        Heartbeat::beat();
        if (microtime(true) > $deadline) {
            throw new \RuntimeException(sprintf('No complete answer from %s within %d s', $url, (int) $timeout));
        }
    }
}
