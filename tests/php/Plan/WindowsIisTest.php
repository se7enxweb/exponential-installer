<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Host\Detector;
use Exponential\Installer\Host\Facts;
use Exponential\Installer\Run\Uninstaller;
use Exponential\Installer\Stack\StackChooser;
use Exponential\Installer\Step\Action\CronTimer;
use Exponential\Installer\Step\Action\IisServe;
use Exponential\Installer\Support\Shell;
use PHPUnit\Framework\TestCase;

/** Windows: the iis stack's choice, its configuration builders, the scheduled task and the uninstall of both. */
final class WindowsIisTest extends TestCase
{
    public function testWindowsChoosesIisAsAdministratorElsePhpsServer(): void
    {
        $f = Facts::fromArray(['os' => 'windows', 'root' => true, 'systemd' => false, 'web_servers' => [], 'listeners' => []]);
        self::assertSame('iis', StackChooser::choose($f, ['velocity_in_kernel' => true])['stack']);
        self::assertSame('php-server', StackChooser::choose($f->with('root', false), ['velocity_in_kernel' => true])['stack']);
        self::assertSame('php-server', StackChooser::choose($f, ['velocity_in_kernel' => true, 'asked' => 'php-server'])['stack'], 'asked for wins');
    }

    public function testTheWindowsBuildFromUname(): void
    {
        self::assertSame(20348, Detector::windowsBuild('build 20348 (Windows Server 2022) AMD64'));
        self::assertSame(26100, Detector::windowsBuild('build 26100 (Windows Server 2025) AMD64'));
        self::assertSame(0, Detector::windowsBuild('#1 SMP PREEMPT_DYNAMIC'));
        self::assertSame('x86_64', Detector::normaliseArch('AMD64'));
    }

    public function testTheKernelsWebConfigWithoutItsHandlers(): void
    {
        $xml = IisServe::webConfig('');
        self::assertStringNotContainsString('<handlers>', $xml, 'the PHP handler is set in applicationHost.config');
        self::assertStringNotContainsString('scriptProcessor=', $xml);
        self::assertStringContainsString('<rule name="exp-front-controller"', $xml);
        self::assertStringContainsString('<requestFiltering', $xml);
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml), 'still well-formed XML');
        // the installation's own copy wins over the one shipped with the installer
        $own = "<?xml version=\"1.0\"?>\n<configuration><system.webServer><handlers><add name=\"x\"/></handlers><rewrite/></system.webServer></configuration>";
        self::assertSame("<?xml version=\"1.0\"?>\n<configuration><system.webServer><rewrite/></system.webServer></configuration>", IisServe::webConfig($own));
    }

    public function testBindingsAndIds(): void
    {
        self::assertSame('http/*:8087:', IisServe::binding('http://localhost:8087'));
        self::assertSame('http/*:80:', IisServe::binding('http://127.0.0.1/'));
        self::assertSame('http/*:80:www.example.com', IisServe::binding('http://www.example.com'));
        self::assertSame(IisServe::id('C:/sites/exponential'), IisServe::id('C:\\sites\\exponential\\'), 'one id whatever the slashes');
        self::assertMatchesRegularExpression('/^exp[0-9a-f]{8}$/', IisServe::id('C:\\inetpub\\exponential'));
        self::assertSame('C:\\PHP' . DIRECTORY_SEPARATOR . 'php-cgi.exe', IisServe::phpCgi('C:\\PHP' . DIRECTORY_SEPARATOR . 'php.exe'));
    }

    public function testTheCronTaskScriptAndName(): void
    {
        self::assertMatchesRegularExpression('/^\\\\Exponential\\\\exp-cron-[0-9a-f]{8}$/', CronTimer::task(['path' => 'C:\\sites\\exponential']));
        $cmd = CronTimer::cronCmd('C:\\sites\\exponential', 'C:\\ProgramData\\Exponential\\installer\\php\\8.5.13\\php.exe');
        self::assertStringContainsString("cd /d \"C:\\sites\\exponential\"\r\n", $cmd);
        self::assertStringContainsString('runcronjobs.php -q >> "C:\\sites\\exponential\\var\\log\\cron.log" 2>&1', $cmd);
    }

    public function testWindowsPathsStayAbsoluteWithTheirDrive(): void
    {
        $p = \Exponential\Installer\Plan\Planner::class;
        self::assertSame('C:/exp/exponential', $p::absolute('C:\\exp\\exponential'));
        self::assertSame('C:/exp/exponential', $p::absolute('c:/exp/x/../exponential/.'));
        self::assertSame('D:/a/site', $p::absolute('site', 'D:\\a'));
        self::assertSame('D:/srv', $p::absolute('\\srv', 'D:\\a'));
        self::assertSame('/root/exponential', $p::absolute('./exponential', '/root'));
        self::assertSame('/srv/x', $p::absolute('/srv/y/../x', '/root'));
    }

    public function testNativeCommandsRunThroughTheHostsShell(): void
    {
        self::assertSame(['cmd.exe', '/d', '/s', '/c', 'appcmd list site'], Shell::argv('appcmd list site', 'Windows'));
        self::assertSame(['sh', '-c', 'systemctl status x'], Shell::argv('systemctl status x', 'Linux'));
    }

    public function testUninstallRunsTheJournaledUndoCommandsNewestFirst(): void
    {
        $appcmd = 'C:\\Windows\\System32\\inetsrv\\appcmd.exe';
        $events = [
            ['event' => 'created', 'kind' => 'commands', 'what' => 'features', 'undo' => [['dism.exe', '/online', '/disable-feature', '/featurename:IIS-CGI']], 'ok_exits' => [0, 3010]],
            ['event' => 'created', 'kind' => 'files', 'files' => ['C:\\ProgramData\\Exponential\\installer\\downloads\\rewrite_amd64_en-US.msi']],
            ['event' => 'created', 'kind' => 'commands', 'what' => 'URL Rewrite', 'undo' => [['msiexec.exe', '/x', 'C:\\ProgramData\\Exponential\\installer\\downloads\\rewrite_amd64_en-US.msi', '/qn']]],
            ['event' => 'created', 'kind' => 'commands', 'what' => 'fastcgi', 'unless_iis_sites' => 'exp', 'undo' => [[$appcmd, 'set', 'config', "/-[fullPath='C:\\PHP\\php-cgi.exe']"]]],
            ['event' => 'created', 'kind' => 'commands', 'what' => 'site', 'undo' => [[$appcmd, 'delete', 'site', 'exp12345678']]],
            ['event' => 'created', 'kind' => 'commands', 'what' => 'bad', 'undo' => ['not a list']],
        ];
        $plan = Uninstaller::plan('C:\\nowhere-' . bin2hex(random_bytes(3)), [], $events);
        $whats = array_column(array_values(array_filter($plan, fn ($i) => in_array($i['kind'], ['commands', 'files'], true))), 'what');
        self::assertSame(['site', 'fastcgi', 'URL Rewrite', 'C:\\ProgramData\\Exponential\\installer\\downloads\\rewrite_amd64_en-US.msi', 'features'], $whats,
            'newest first: the site before the FastCGI application, msiexec /x before its MSI goes');
        $fastcgi = array_values(array_filter($plan, fn ($i) => $i['what'] === 'fastcgi'))[0];
        self::assertSame('exp', $fastcgi['data']['unless_iis_sites']);
        $features = array_values(array_filter($plan, fn ($i) => $i['what'] === 'features'))[0];
        self::assertSame([0, 3010], $features['data']['ok_exits']);
    }
}
