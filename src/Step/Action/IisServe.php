<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Support\Heartbeat;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Serves a site with IIS on Windows (stack iis): PHP for Windows over FastCGI, IIS URL Rewrite, the kernel's
 * web.config, one application pool per site.
 *
 * - IIS and its CGI feature are Windows features: the ones that were off are turned on (dism) and journaled, so an
 *   uninstall turns off exactly those.
 * - URL Rewrite 2.1 comes from Microsoft as an MSI, pinned by sha256 (the signed manifest's windows.url_rewrite, else
 *   the pin here); the MSI is kept, so an uninstall can remove the module again.
 * - FastCGI runs the php-cgi.exe beside the installer's PHP (install.ps1's PHP for Windows). The PHP handler is set
 *   for the site in applicationHost.config (handlers may not be overridden in a site's web.config by default); the
 *   site's web.config is the kernel's own (doc/eng-us/examples/web-servers/web.config, or the copy shipped here for
 *   versions without it) without its handlers block.
 * - The pool's identity (IIS AppPool\<id>) may read the site and write var/ (icacls).
 * - Every change is journaled with the command that undoes it (kind commands), for uninstall.
 */
final class IisServe extends BaseAction
{
    /** IIS URL Rewrite 2.1 (x64) from Microsoft; the signed manifest's windows.url_rewrite wins when present. */
    public const URL_REWRITE = ['version' => '2.1', 'url' => 'https://download.microsoft.com/download/1/2/8/128E2E22-C1B9-44A4-BE2A-5859ED1D4592/rewrite_amd64_en-US.msi',
        'sha256' => '37342ff2f585f263f34f48e9de59eb1051d61015a8e967dbde4075716230a32a'];

    /** The Windows features IIS needs for PHP over FastCGI and the kernel's web.config. */
    public const FEATURES = ['IIS-WebServerRole', 'IIS-WebServer', 'IIS-CommonHttpFeatures', 'IIS-StaticContent', 'IIS-DefaultDocument', 'IIS-HttpErrors',
        'IIS-ApplicationDevelopment', 'IIS-CGI', 'IIS-Security', 'IIS-RequestFiltering', 'IIS-HealthAndDiagnostics', 'IIS-HttpLogging', 'IIS-ManagementConsole'];

    public const HANDLER = 'PHP_via_FastCGI_exp';

    public function name(): string
    {
        return 'iis.serve';
    }

    public function schema(): array
    {
        return self::object(['path' => ['type' => 'string'], 'url' => ['type' => 'string']], ['path', 'url']);
    }

    public function describe(array $with): string
    {
        return "IIS with PHP over FastCGI serves {$with['url']}";
    }

    /** The site's and its pool's name: exp + 8 hex characters of the path (the same id as the Linux stacks). */
    public static function id(string $path): string
    {
        return 'exp' . substr(sha1(rtrim(str_replace('\\', '/', $path), '/')), 0, 8);
    }

    public static function appcmd(Context $context): string
    {
        $w = (array) ($context->facts->get('windows') ?? []);
        return (string) ($w['appcmd'] ?? 'C:\\Windows\\System32\\inetsrv\\appcmd.exe');
    }

    /** php-cgi.exe beside the PHP the installer runs on. */
    public static function phpCgi(string $php): string
    {
        return dirname($php) . DIRECTORY_SEPARATOR . 'php-cgi.exe';
    }

    /**
     * The kernel's web.config for IIS without its handlers block (the PHP handler lives in applicationHost.config),
     * from the installation, else the copy shipped with the installer. Pure.
     */
    public static function webConfig(string $kernelCopy): string
    {
        $xml = $kernelCopy !== '' ? $kernelCopy : (string) file_get_contents(dirname(__DIR__, 2) . '/Stack/iis-web.config');
        $xml = (string) preg_replace('#\s*<!--(?:(?!-->).)*?FastCGI\. Only the front controllers.*?-->#s', '', $xml);
        $xml = (string) preg_replace('#\s*<handlers>.*?</handlers>#s', '', $xml);
        return $xml;
    }

    /** The binding of a URL: http/*:<port>: (any host name for localhost and addresses, else that host). */
    public static function binding(string $url): string
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'localhost');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 80);
        $any = $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false;
        return "http/*:$port:" . ($any ? '' : $host);
    }

    public function check(array $with, Context $context): Check
    {
        $path = (string) (realpath($with['path']) ?: $with['path']);
        $id = self::id($path);
        $r = $context->runner->run([self::appcmd($context), 'list', 'site', $id], null, [], null, 30);
        if ($r->ok() && str_contains($r->out, $id) && $this->answers($context, rtrim($with['url'], '/') . '/')) {
            return Check::done("IIS serves the site ($id)", ['engine' => 'iis', 'services' => $this->services($path, $with['url'], $context)]);
        }
        return Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        if ($context->facts->get('os') !== 'windows') {
            throw new StepFailed('The iis stack runs on Windows only', ErrorClass::SERVE, 'Use apache-fpm, nginx-fpm or Velocity on this host.');
        }
        if (!$context->facts->get('root')) {
            throw new StepFailed('Setting up IIS needs an elevated PowerShell (Run as Administrator)', ErrorClass::PERMISSION, 'Run install.ps1 as Administrator, or --set=serve=php for a development install.');
        }
        $path = (string) (realpath($with['path']) ?: $with['path']);
        $id = self::id($path);
        $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
        $php = $context->php();
        $cgi = self::phpCgi($php);
        if (!is_file($cgi)) {
            throw new StepFailed("No php-cgi.exe beside $php", ErrorClass::SERVE, 'Run the installer through install.ps1, which brings PHP for Windows with php-cgi.exe.');
        }

        // 1. IIS with CGI: the Windows features that are off are turned on (3010: done, a restart is due later)
        $this->features($context);
        $appcmd = self::appcmd($context);
        if (!is_file($appcmd)) {
            throw new StepFailed("IIS is on, but there is no $appcmd", ErrorClass::SERVE);
        }
        // 2. URL Rewrite
        $this->urlRewrite($context);

        // 3. FastCGI: php-cgi.exe as a FastCGI application (shared by every site of this PHP)
        $listed = $context->runner->run([$appcmd, 'list', 'config', '-section:system.webServer/fastCgi'], null, [], null, 60);
        if (!str_contains(strtolower($listed->out), strtolower("fullPath=\"$cgi\""))) {
            $this->exec($context, [$appcmd, 'set', 'config', '-section:system.webServer/fastCgi',
                "/+[fullPath='$cgi',maxInstances='0',instanceMaxRequests='10000',activityTimeout='600',requestTimeout='600']", '/commit:apphost'], ErrorClass::SERVE);
            $this->exec($context, [$appcmd, 'set', 'config', '-section:system.webServer/fastCgi',
                "/+[fullPath='$cgi'].environmentVariables.[name='PHP_FCGI_MAX_REQUESTS',value='10000']", '/commit:apphost'], ErrorClass::SERVE);
            $context->journal->log('created', ['kind' => 'commands', 'what' => "the FastCGI application $cgi (when no other exp site is left)", 'unless_iis_sites' => 'exp',
                'undo' => [[$appcmd, 'set', 'config', '-section:system.webServer/fastCgi', "/-[fullPath='$cgi']", '/commit:apphost']]]);
        }

        // 4. the pool and the site
        $pools = $context->runner->run([$appcmd, 'list', 'apppool', $id], null, [], null, 30);
        if (!str_contains($pools->out, "\"$id\"")) {
            $this->exec($context, [$appcmd, 'add', 'apppool', "/name:$id", '/managedPipelineMode:Integrated'], ErrorClass::SERVE);
            $context->journal->log('created', ['kind' => 'commands', 'what' => "the IIS application pool $id", 'undo' => [[$appcmd, 'delete', 'apppool', $id]]]);
        }
        $sites = $context->runner->run([$appcmd, 'list', 'site', $id], null, [], null, 30);
        if (!str_contains($sites->out, "\"$id\"")) {
            $this->exec($context, [$appcmd, 'add', 'site', "/name:$id", '/bindings:' . self::binding($with['url']), "/physicalPath:$path"], ErrorClass::SERVE);
            $context->journal->log('created', ['kind' => 'commands', 'what' => "the IIS site $id on port $port", 'undo' => [[$appcmd, 'delete', 'site', $id]]]);
        }
        $this->exec($context, [$appcmd, 'set', 'app', "$id/", "/applicationPool:$id"], ErrorClass::SERVE);
        // the PHP handler first, before the static file handler; set for this site in applicationHost.config
        $handlers = $context->runner->run([$appcmd, 'list', 'config', $id, '-section:system.webServer/handlers'], null, [], null, 60);
        if (!str_contains($handlers->out, self::HANDLER)) {
            $this->exec($context, [$appcmd, 'set', 'config', $id, '-section:system.webServer/handlers',
                "/+[@start,name='" . self::HANDLER . "',path='*.php',verb='GET,HEAD,POST,PUT,PATCH,DELETE,OPTIONS',modules='FastCgiModule',scriptProcessor='$cgi',resourceType='File',requireAccess='Script']",
                '/commit:apphost'], ErrorClass::SERVE);
        }
        // anonymous requests run as the pool's identity (not IUSR), which may write var/
        $this->exec($context, [$appcmd, 'set', 'config', $id, '-section:system.webServer/security/authentication/anonymousAuthentication', '/userName:', '/commit:apphost'], ErrorClass::SERVE);

        // 5. rights: the pool reads the site and writes var/; IIS reads PHP
        $identity = "IIS AppPool\\$id";
        @mkdir("$path/var", 0775, true);
        $this->exec($context, ['icacls', $path, '/grant', "$identity:(OI)(CI)RX", '/T', '/C', '/Q'], ErrorClass::PERMISSION, null, [], 1800);
        $this->exec($context, ['icacls', "$path\\var", '/grant', "$identity:(OI)(CI)M", '/T', '/C', '/Q'], ErrorClass::PERMISSION, null, [], 1800);
        $phpDir = dirname($php);
        $this->exec($context, ['icacls', $phpDir, '/grant', 'IIS_IUSRS:(OI)(CI)RX', '/C', '/Q'], ErrorClass::PERMISSION);
        $context->journal->log('created', ['kind' => 'commands', 'what' => "the rights of $identity and IIS_IUSRS", 'undo' => [['icacls', $phpDir, '/remove', 'IIS_IUSRS', '/C', '/Q']]]);

        // 6. web.config: the kernel's rules
        $webConfig = "$path\\web.config";
        $existed = is_file($webConfig);
        $kernelCopy = (string) @file_get_contents("$path/doc/eng-us/examples/web-servers/web.config");
        file_put_contents($webConfig, self::webConfig($kernelCopy));
        if (!$existed) {
            $context->journal->log('created', ['kind' => 'files', 'files' => [$webConfig]]);
        }

        // 7. start
        $context->runner->run(['net', 'start', 'W3SVC'], null, [], null, 120);
        $context->runner->run([$appcmd, 'start', 'apppool', $id], null, [], null, 60);
        $context->runner->run([$appcmd, 'start', 'site', $id], null, [], null, 60);
        for ($i = 0; $i < 60; $i++) {
            if ($this->answers($context, rtrim($with['url'], '/') . '/')) {
                return new Outcome("IIS with PHP over FastCGI serves {$with['url']}", ['path' => $path],
                    ['engine' => 'iis', 'services' => $this->services($path, $with['url'], $context), 'site' => $id]);
            }
            Heartbeat::sleep(0.5);
        }
        throw new StepFailed("The site does not answer at {$with['url']} through IIS (site $id; logs in %SystemDrive%\\inetpub\\logs\\LogFiles)", ErrorClass::SERVE);
    }

    /** Turns on the IIS features that are off, journaled for uninstall. */
    private function features(Context $context): void
    {
        $off = [];
        foreach (self::FEATURES as $f) {
            $r = $context->runner->run(['dism.exe', '/online', '/get-featureinfo', "/featurename:$f", '/English'], null, [], null, 300);
            if (!preg_match('/State : Enabled/i', $r->out)) {
                $off[] = $f;
            }
        }
        if ($off === []) {
            return;
        }
        $context->line('turning on the Windows features ' . implode(', ', $off) . ' (dism)');
        $argv = ['dism.exe', '/online', '/enable-feature', '/all', '/norestart', '/quiet'];
        foreach ($off as $f) {
            $argv[] = "/featurename:$f";
        }
        $context->journal->log('exec', ['argv' => $argv]);
        $r = $context->runner->run($argv, null, [], fn (string $l) => $context->line($l), 3600);
        if (!in_array($r->exit, [0, 3010], true)) {
            throw new StepFailed('dism could not turn on IIS (exit ' . $r->exit . '): ' . $r->tail(4), ErrorClass::PACKAGE_MANAGER);
        }
        $undo = ['dism.exe', '/online', '/disable-feature', '/norestart', '/quiet'];
        foreach (array_reverse($off) as $f) {
            $undo[] = "/featurename:$f";
        }
        $context->journal->log('created', ['kind' => 'commands', 'what' => 'the Windows features the installer turned on (' . implode(', ', $off) . ')', 'undo' => [$undo], 'ok_exits' => [0, 3010]]);
    }

    /** IIS URL Rewrite 2.1 from its pinned MSI, kept for the uninstall. */
    private function urlRewrite(Context $context): void
    {
        $w = (array) ($context->facts->get('windows') ?? []);
        $dll = ($w['system_root'] ?? 'C:\\Windows') . '\\System32\\inetsrv\\rewrite.dll';
        if (is_file($dll)) {
            return;
        }
        $pin = (array) ($context->vars['manifest']['windows']['url_rewrite'] ?? self::URL_REWRITE);
        $dir = ($w['program_data'] ?? 'C:\\ProgramData') . '\\Exponential\\installer\\downloads';
        @mkdir($dir, 0755, true);
        $msi = $dir . '\\' . basename((string) parse_url((string) $pin['url'], PHP_URL_PATH));
        if (!is_file($msi) || hash_file('sha256', $msi) !== $pin['sha256']) {
            try {
                $context->http->download((string) $pin['url'], $msi, (string) $pin['sha256'], $context->progress('IIS URL Rewrite'));
            } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
                throw new StepFailed($e->getMessage(), ErrorClass::CHECKSUM);
            } catch (\RuntimeException $e) {
                throw new StepFailed($e->getMessage(), ErrorClass::NETWORK);
            }
        }
        $this->exec($context, ['msiexec.exe', '/i', $msi, '/qn', '/norestart'], ErrorClass::PACKAGE_MANAGER);
        // journaled in this order so that an uninstall (newest first) runs msiexec /x before the MSI goes
        $context->journal->log('created', ['kind' => 'files', 'files' => [$msi]]);
        $context->journal->log('created', ['kind' => 'commands', 'what' => 'IIS URL Rewrite ' . ($pin['version'] ?? ''), 'undo' => [['msiexec.exe', '/x', $msi, '/qn', '/norestart']], 'ok_exits' => [0, 1605, 3010]]);
    }

    /** @return list<array<string,mixed>> */
    public function services(string $path, string $url, Context $context): array
    {
        $id = self::id($path);
        $a = self::appcmd($context);
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 80);
        $q = fn (string $s) => str_contains($s, ' ') ? "\"$s\"" : $s;
        return [['name' => 'web', 'what' => "IIS site $id on port $port (application pool $id, PHP over FastCGI)", 'kind' => 'iis',
            'commands' => ['start' => $q($a) . " start site $id", 'stop' => $q($a) . " stop site $id", 'restart' => $q($a) . " recycle apppool $id",
                'reload' => $q($a) . " recycle apppool $id", 'status' => $q($a) . " list site $id"],
            'logs' => ['%SystemDrive%\\inetpub\\logs\\LogFiles', $path . '\\var\\log']]];
    }

    private function answers(Context $context, string $url): bool
    {
        try {
            $s = (int) $context->http->request('GET', $url, null, [], ['follow' => false])['status'];
            return $s > 0 && $s < 500;
        } catch (\Throwable) {
            return false;
        }
    }
}
