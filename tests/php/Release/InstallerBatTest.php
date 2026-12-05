<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * installer.bat as bin/release builds it: CRLF only, ASCII only, no placeholder left, the sha256 of the install.ps1 it
 * was built from pinned inside, both download addresses of install.ps1 (the route and the versioned dl/ copy), every
 * argument passed on with %*, and the exit code handed back to cmd.
 */
final class InstallerBatTest extends TestCase
{
    private static string $dir;
    private static string $bat;
    private static string $ps1;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 3);
        self::$dir = sys_get_temp_dir() . '/exp-bat-test-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700, true);
        self::$ps1 = self::$dir . '/install.ps1';
        file_put_contents(self::$ps1, "# a stand-in install.ps1\r\nexit 0\r\n");
        self::$bat = self::$dir . '/installer.bat';
        exec(sprintf('%s %s installer-bat --out=%s --base=%s --ps1=%s --version=9.8.7.6 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg("$root/bin/release"),
            escapeshellarg(self::$bat), escapeshellarg('https://install.example.test/'), escapeshellarg(self::$ps1)), $out, $rc);
        self::assertSame(0, $rc, implode("\n", $out));
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$bat, self::$ps1] as $f) {
            @unlink($f);
        }
        @rmdir(self::$dir);
    }

    public function testCrlfAndAsciiOnly(): void
    {
        $bat = (string) file_get_contents(self::$bat);
        self::assertStringStartsWith("@echo off\r\n", $bat);
        self::assertSame(0, preg_match("/(?<!\r)\n/", $bat), 'a line ends in LF without CR');
        self::assertSame(0, preg_match('/[^\x09\x0a\x0d\x20-\x7e]/', $bat), 'a character outside printable ASCII');
        self::assertSame(0, preg_match('/@[A-Z0-9_]+@/', $bat), 'a placeholder was left');
    }

    public function testPinsTheInstallPs1ItWasBuiltFrom(): void
    {
        $bat = (string) file_get_contents(self::$bat);
        self::assertStringContainsString('set "EXP_BAT_PS1_SHA256=' . hash_file('sha256', self::$ps1) . "\"\r\n", $bat);
        self::assertStringContainsString('set "EXP_BAT_VERSION=9.8.7.6"', $bat);
        self::assertStringContainsString('set "EXP_BAT_BASE=https://install.example.test"', $bat);
        self::assertStringContainsString('%EXP_BAT_BASE%/expinstaller/script/ps1', $bat);
        self::assertStringContainsString('%EXP_BAT_BASE%/dl/install-%EXP_BAT_VERSION%.ps1', $bat);
        // the comparison decides, and a mismatch ends with exit 3 before anything runs
        self::assertStringContainsString('if /i "%EXP_BAT_GOT%"=="%EXP_BAT_PS1_SHA256%" goto :verified', $bat);
        self::assertMatchesRegularExpression('/:mismatch\r\n(?:(?!:verified)[^\n]*\n)*?endlocal & exit \/b 3\r\n/', $bat);
    }

    public function testPassesEveryArgumentAndTheExitCode(): void
    {
        $bat = (string) file_get_contents(self::$bat);
        self::assertStringContainsString('"%EXP_BAT_PS%" -NoProfile -ExecutionPolicy Bypass -File "%EXP_BAT_PS1%" %*' . "\r\n" . 'set "EXP_BAT_RC=%ERRORLEVEL%"', $bat);
        self::assertStringContainsString('endlocal & exit /b %EXP_BAT_RC%', $bat);
        // no delayed expansion: an argument with ! reaches install.ps1 as typed
        self::assertStringContainsString('setlocal EnableExtensions DisableDelayedExpansion', $bat);
    }

    public function testTheFallbackSaysANewerInstallerBatIsOut(): void
    {
        $bat = (string) file_get_contents(self::$bat);
        // only when the versioned dl/ copy matched after the route answered another install.ps1 (not when the route
        // could not be reached at all), on stderr, with the one-liner that fetches the new installer.bat
        self::assertStringContainsString('if /i "%EXP_BAT_GOT%"=="%EXP_BAT_PS1_SHA256%" goto :fallback', $bat);
        self::assertMatchesRegularExpression('/:fallback\r\n(?:rem [^\r]*\r\n)?if "%EXP_BAT_FIRST%"=="none" goto :verified\r\n/', $bat);
        self::assertStringContainsString('echo exp-installer: Note: a newer installer.bat is out (this one is %EXP_BAT_VERSION%', $bat);
        self::assertStringContainsString('echo exp-installer: Get the new one with: curl -fsSLo %%TEMP%%\\exp-installer.bat %EXP_BAT_BASE%/installer.bat ^&^& %%TEMP%%\\exp-installer.bat 1>&2' . "\r\n", $bat);
        $fallback = substr($bat, (int) strpos($bat, "\r\n:fallback\r\n"), (int) strpos($bat, "\r\n:verified\r\n") - (int) strpos($bat, "\r\n:fallback\r\n"));
        self::assertSame(2, substr_count($fallback, ' 1>&2'), 'both lines on stderr');
        // the route's own install.ps1 goes straight to :verified, without a notice
        self::assertStringContainsString("call :sha256\r\nif /i \"%EXP_BAT_GOT%\"==\"%EXP_BAT_PS1_SHA256%\" goto :verified\r\nset \"EXP_BAT_FIRST=%EXP_BAT_GOT%\"", $bat);
    }

    public function testRefusesAMissingInstallPs1(): void
    {
        $root = dirname(__DIR__, 3);
        exec(sprintf('%s %s installer-bat --out=%s --base=https://x.test --ps1=%s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg("$root/bin/release"),
            escapeshellarg(self::$dir . '/never.bat'), escapeshellarg(self::$dir . '/missing.ps1')), $out, $rc);
        self::assertSame(1, $rc);
        self::assertFileDoesNotExist(self::$dir . '/never.bat');
    }
}
