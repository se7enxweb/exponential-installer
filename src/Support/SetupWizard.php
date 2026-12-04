<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/**
 * The unattended path of Exponential before 6.0.15 (which has no exp:install): a kickstart.ini with every step on
 * Continue=true, then the web setup wizard walked over HTTP - each page's form posted back with its Next button -
 * until it leaves the wizard ("Finished"). Only the system check's time zone test is ignored (UTC is a valid
 * choice); any other failed check stops the walk with its text.
 */
final class SetupWizard
{
    /** @var array<string,string> */
    private array $cookies = [];

    /** @var list<string> */
    public array $steps = [];

    public function __construct(private string $base, private float $timeout = 900.0)
    {
    }

    /** @param array<string,string|array<string,string>> $blocks section => settings */
    public static function kickstartIni(array $blocks): string
    {
        $out = "# written by exp-install for the setup wizard; removed when the install has finished\n";
        foreach ($blocks as $section => $settings) {
            $out .= "\n[$section]\nContinue=true\n";
            foreach ($settings as $k => $v) {
                if (is_array($v)) {
                    $out .= "{$k}[]\n";
                    foreach ($v as $item) {
                        $out .= "{$k}[]=$item\n";
                    }
                } else {
                    $out .= "$k=$v\n";
                }
            }
        }
        return $out;
    }

    /**
     * Walks the wizard. Returns the text of the final page.
     *
     * @param \Closure(string):void|null $onStep
     */
    public function run(?\Closure $onStep = null, int $maxSteps = 40): string
    {
        $html = $this->request('GET', $this->base . '/');
        $last = '';
        $repeat = 0;
        for ($i = 0; $i < $maxSteps; $i++) {
            if (!preg_match('/name="eZSetup_current_step" value="([^"]*)"/', $html, $m)) {
                throw new \RuntimeException('Not a setup wizard page: ' . self::text($html, 300));
            }
            $step = $m[1];
            $this->steps[] = $step;
            if ($onStep !== null) {
                $onStep($step);
            }
            $repeat = $step === $last ? $repeat + 1 : 0;
            if ($repeat >= 2) {
                throw new \RuntimeException("The setup wizard stays at step $step: " . self::issues($html));
            }
            $last = $step;
            $html = $this->request('POST', $this->base . '/index.php', self::fields($html));
            if (!str_contains($html, 'eZSetup_current_step')) {
                $text = self::text($html, 4000);
                if (stripos($text, 'Finished') === false) {
                    throw new \RuntimeException('The setup wizard ended without "Finished": ' . self::text($html, 400));
                }
                return $text;
            }
        }
        throw new \RuntimeException('The setup wizard did not finish in ' . $maxSteps . ' steps');
    }

    /** @return array<string,string> the form's fields with its Next button */
    public static function fields(string $html): array
    {
        if (!preg_match('/<form[^>]*method="post"[^>]*>(.*?)<\/form>/is', $html, $f)) {
            return [];
        }
        $fields = [];
        preg_match_all('/<input([^>]*)>/i', $f[1], $inputs);
        foreach ($inputs[1] as $attr) {
            if (!preg_match('/name="([^"]*)"/', $attr, $n)) {
                continue;
            }
            $type = preg_match('/type="([^"]*)"/i', $attr, $t) ? strtolower($t[1]) : 'text';
            if (in_array($type, ['submit', 'button', 'image', 'reset'], true)) {
                continue;
            }
            if (in_array($type, ['checkbox', 'radio'], true) && !preg_match('/\bchecked\b/i', $attr)) {
                continue;
            }
            $fields[html_entity_decode($n[1])] = preg_match('/value="([^"]*)"/', $attr, $v) ? html_entity_decode($v[1]) : '';
        }
        preg_match_all('/<select[^>]*name="([^"]*)"[^>]*>(.*?)<\/select>/is', $f[1], $selects, PREG_SET_ORDER);
        foreach ($selects as $s) {
            if (preg_match('/<option[^>]*value="([^"]*)"[^>]*selected/i', $s[2], $o) || preg_match('/<option[^>]*value="([^"]*)"/i', $s[2], $o)) {
                $fields[html_entity_decode($s[1])] = html_entity_decode($o[1]);
            }
        }
        // UTC is a valid time zone: the only system check the walk accepts as it is
        if (str_contains($f[1], 'name="timezone_Ignore"')) {
            $fields['timezone_Ignore'] = '1';
        }
        $fields['eZSetup_next_button'] = 'Next';
        return $fields;
    }

    private static function text(string $html, int $max): string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('/<(script|style)\b.*?<\/\1>/is', '', $html))));
        return mb_substr(html_entity_decode($t), 0, $max);
    }

    private static function issues(string $html): string
    {
        $t = self::text($html, 20000);
        $p = stripos($t, 'Issues');
        return mb_substr($p === false ? $t : substr($t, $p), 0, 500);
    }

    /** @param array<string,string>|null $post */
    private function request(string $method, string $url, ?array $post = null): string
    {
        $headers = ['User-Agent: exp-install (setup wizard)'];
        if ($this->cookies !== []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        if ($post !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $post === null ? '' : http_build_query($post),
            'ignore_errors' => true, 'timeout' => $this->timeout, 'follow_location' => 0,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new \RuntimeException("The setup wizard does not answer at $url");
        }
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $m)) {
                $this->cookies[$m[1]] = $m[2];
            }
        }
        return (string) $body;
    }
}
