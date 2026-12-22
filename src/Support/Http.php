<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/**
 * A minimal HTTP client on PHP streams (no curl needed, the static PHP build has openssl). Every request carries
 * the installer's User-Agent, which the server parses for its counters: no other identifying data is sent. $headers
 * go with every request too: X-Exp-Internal: 1 for our own automation (EXP_TELEMETRY_CHANNEL_INTERNAL=1), which keeps
 * its requests out of the public figures.
 */
class Http
{
    /** @param array<string,string> $headers sent with every request */
    public function __construct(private string $userAgent, private float $timeout = 30.0, private array $headers = [])
    {
        // the http:// wrapper's connect limit is default_socket_timeout ('timeout' below bounds each read)
        if ((int) ini_get('default_socket_timeout') > 20 || (int) ini_get('default_socket_timeout') <= 0) {
            ini_set('default_socket_timeout', '20');
        }
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed> $options cookies (array), follow (bool)
     * @return array{status:int,headers:array<string,list<string>>,body:string,ms:int}
     */
    public function request(string $method, string $url, ?string $body = null, array $headers = [], array $options = []): array
    {
        $headers += ['User-Agent' => $this->userAgent, 'Accept' => '*/*'] + $this->headers;
        if (!empty($options['cookies'])) {
            $headers['Cookie'] = implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($options['cookies']), $options['cookies']));
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => $body ?? '',
                'timeout' => $this->timeout,
                'ignore_errors' => true,
                'follow_location' => ($options['follow'] ?? true) ? 1 : 0,
                'max_redirects' => 5,
                'protocol_version' => 1.1,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $start = microtime(true);
        $responseBody = @file_get_contents($url, false, $ctx);
        $ms = (int) ((microtime(true) - $start) * 1000);
        /** @var list<string> $raw */
        $raw = $http_response_header ?? [];
        if ($responseBody === false && $raw === []) {
            $err = error_get_last()['message'] ?? 'no answer';
            throw new \RuntimeException("HTTP $method $url failed: $err");
        }
        // with redirects PHP lists every response's headers; keep the last block
        $status = 0;
        $parsed = [];
        foreach ($raw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
                $parsed = [];
                continue;
            }
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $parsed[strtolower(trim($k))][] = trim($v);
            }
        }
        return ['status' => $status, 'headers' => $parsed, 'body' => (string) $responseBody, 'ms' => $ms];
    }

    /** @return array<string,string> the headers sent with every request */
    public function headers(): array
    {
        return $this->headers;
    }

    public function get(string $url, array $headers = []): array
    {
        return $this->request('GET', $url, null, $headers);
    }

    /** Downloads to $target and checks sha256 before the file is moved into place. */
    public function download(string $url, string $target, string $sha256, ?\Closure $progress = null): void
    {
        // streamed in chunks: bundles are hundreds of MB, far above PHP's memory_limit
        $h = ['User-Agent' => $this->userAgent] + $this->headers;
        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'header' => implode("\r\n", array_map(fn ($k, $v) => "$k: $v", array_keys($h), $h)), 'timeout' => $this->timeout, 'follow_location' => 1, 'max_redirects' => 5, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $in = @fopen($url, 'rb', false, $ctx);
        if ($in === false) {
            throw new \RuntimeException("Download of $url failed: " . (error_get_last()['message'] ?? 'no answer'));
        }
        $status = 0;
        foreach (stream_get_meta_data($in)['wrapper_data'] ?? [] as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        // a status exists only for http(s); file:// and other local wrappers have none
        if ($status !== 200 && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            fclose($in);
            throw new \RuntimeException("Download of $url answered $status");
        }
        $tmp = $target . '.part';
        $out = fopen($tmp, 'wb');
        if ($out === false) {
            fclose($in);
            throw new \RuntimeException("Cannot write $tmp");
        }
        $total = 0;
        foreach (stream_get_meta_data($in)['wrapper_data'] ?? [] as $line) {
            if (is_string($line) && preg_match('/^Content-Length:\s*(\d+)/i', $line, $m)) {
                $total = (int) $m[1];
            }
        }
        $hash = hash_init('sha256');
        $start = microtime(true);
        $bytes = 0;
        // the progress display gets a bounded share of the time: a slow frame must never slow the download itself
        $budget = new UiBudget();
        while (!feof($in)) {
            Heartbeat::beat();
            $chunk = fread($in, 1 << 20);
            if ($chunk === false) {
                break;
            }
            hash_update($hash, $chunk);
            fwrite($out, $chunk);
            $bytes += strlen($chunk);
            if ($progress !== null && $budget->due()) {
                $budget->run(static fn () => $progress($bytes, $total, microtime(true) - $start));
            }
        }
        fclose($in);
        fclose($out);
        if ($progress !== null) {
            $progress($bytes, $total ?: $bytes, microtime(true) - $start);
        }
        $this->lastDownload = ['bytes' => $bytes, 'seconds' => microtime(true) - $start];
        $actual = hash_final($hash);
        if (!hash_equals(strtolower($sha256), $actual)) {
            @unlink($tmp);
            throw new ChecksumMismatch($url, $sha256, $actual);
        }
        rename($tmp, $target);
    }

    /** @var array{bytes:int,seconds:float}|null size and time of the last download (for speed buckets) */
    public ?array $lastDownload = null;
}
