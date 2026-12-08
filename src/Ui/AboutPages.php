<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

use Exponential\Installer\Version;

/**
 * The About and Credits pages: pure text in sections (a heading and its lines), shared by the full screen (a pager),
 * plain output and --json. The art is the box mark only, never a wordmark or a name.
 */
final class AboutPages
{
    public const LINKS = [
        'Install' => 'https://install.exponential.earth',
        'Documentation' => 'https://doc.exponential.earth',
        'Share (extensions, designs, packages)' => 'https://share.exponential.earth',
        'Exponential on GitHub' => 'https://github.com/se7enxweb/exponential',
        'This installer on GitHub' => 'https://github.com/se7enxweb/exponential-installer',
        'The awesome list' => 'https://github.com/se7enxweb/exponential-extensions-awesome-documentation',
    ];

    /**
     * The mark of the exponential.earth header (its SVG, left of the wordmark): a larger light square at the top left
     * and an orange square in front of it, offset down and to the right, both outlined dark. Rasterised from the SVG
     * geometry (back 0.3-36.1 x 0.4-37.3, front 13.9-46.5 x 13.5-46 units) at 2.3 units a column and 4.6 a row, since
     * a terminal cell is about twice as tall as it is wide. The front square is drawn over the back one.
     */
    public const BACK = [0, 0, 15, 7];     // col, row, last col, last row
    public const FRONT = [6, 3, 20, 9];

    /**
     * Rows of [text, role] runs; role "back" (light fill), "front" (orange fill) or "ink" (empty). The outline
     * characters are the same with or without colour, so the overlap stays visible in a terminal without colour.
     *
     * @return list<list<array{0:string,1:string}>>
     */
    public static function boxes(bool $utf8, bool $color = true): array
    {
        $g = $utf8 ? ['tl' => '┌', 'tr' => '┐', 'bl' => '└', 'br' => '┘', 'h' => '─', 'v' => '│']
                   : ['tl' => '+', 'tr' => '+', 'bl' => '+', 'br' => '+', 'h' => '-', 'v' => '|'];
        $cell = static function (array $box, int $c, int $r) use ($g): ?string {
            [$c0, $r0, $c1, $r1] = $box;
            if ($c < $c0 || $c > $c1 || $r < $r0 || $r > $r1) {
                return null;
            }
            $top = $r === $r0;
            $bottom = $r === $r1;
            $left = $c === $c0;
            $right = $c === $c1;
            return match (true) {
                $top && $left => $g['tl'], $top && $right => $g['tr'], $bottom && $left => $g['bl'], $bottom && $right => $g['br'],
                $top || $bottom => $g['h'], $left || $right => $g['v'], default => ' ',
            };
        };
        $rows = [];
        for ($r = 0; $r <= max(self::BACK[3], self::FRONT[3]); $r++) {
            $runs = [];
            for ($c = 0; $c <= max(self::BACK[2], self::FRONT[2]); $c++) {
                $ch = $cell(self::FRONT, $c, $r);
                $role = 'front';
                if ($ch === null) {
                    $ch = $cell(self::BACK, $c, $r);
                    $role = 'back';
                }
                if ($ch === null) {
                    [$ch, $role] = [' ', 'ink'];
                }
                if ($runs !== [] && $runs[count($runs) - 1][1] === $role) {
                    $runs[count($runs) - 1][0] .= $ch;
                } else {
                    $runs[] = [$ch, $role];
                }
            }
            if ($runs[count($runs) - 1][1] === 'ink') {
                $runs[count($runs) - 1][0] = rtrim($runs[count($runs) - 1][0]);
            }
            $rows[] = $runs;
        }
        return $rows;
    }

    /** The box mark as plain lines (plain output, tests). @return list<string> */
    public static function boxLines(bool $utf8, bool $color = true): array
    {
        return array_map(static fn (array $row): string => implode('', array_column($row, 0)), self::boxes($utf8, $color));
    }

    /**
     * @param list<array{name:string,summary:string,description:string,thumbnail:string}> $packages site packages of the index
     * @return list<array{title:string,lines:list<string>}>
     */
    public static function about(array $packages, string $exponentialVersion = '', string $installerVersion = Version::VERSION): array
    {
        $links = [];
        foreach (self::LINKS as $label => $url) {
            $links[] = sprintf('%-38s %s', $label, $url);
        }
        $site = [];
        foreach ($packages as $p) {
            $site[] = sprintf('%-24s %s', $p['name'], $p['summary']);
        }
        if ($site === []) {
            $site[] = 'The package index did not answer (offline?): exp-install packages lists them when it does.';
        }
        return [
            ['title' => 'Exponential Installer ' . $installerVersion, 'lines' => self::para([
                'One command from an empty machine to a running Exponential site: it finds or brings PHP, checks every',
                'download against a signed manifest, gets Exponential' . ($exponentialVersion !== '' ? " ($exponentialVersion by default)" : '') . ', runs the setup wizard with',
                'the site package you choose, serves the site (Velocity, Apache, nginx, Caddy, OpenLiteSpeed, IIS or',
                'PHP\'s own server), sets up the cronjobs, and proves it: the front page answers and the administrator',
                'can log in before it says PASS. Every change is journaled, so uninstall removes exactly what it added.',
            ])],
            ['title' => 'What Exponential is', 'lines' => self::para([
                'Exponential is an open source content management system and framework in PHP: content classes you',
                'define yourself, a tree of locations, versions and translations of every object, roles and policies,',
                'workflows, a template language (and Smarty), multisite by host name, clustering, REST and SOAP, and',
                'an administration interface for editors. It runs on PHP 8.1 to 8.5 with SQLite, MySQL, MariaDB,',
                'PostgreSQL and more.',
            ])],
            ['title' => 'Where it comes from', 'lines' => self::rows([
                '1999   eZ Systems in Skien, Norway, released eZ Publish, one of the first open source PHP content',
                '       management systems.',
                '2002   eZ Publish 3 brought the kernel that Exponential still stands on: content classes, the',
                '       template engine, siteaccesses, extensions and packages.',
                '2008   eZ Publish 4 moved the kernel to PHP 5 and grew the extension ecosystem (ezwebin, ezflow).',
                '2012   eZ Publish 5 put a Symfony stack in front of it and kept the kernel as its legacy core.',
                'Later  eZ Systems went on with a new platform; the community and 7x kept the kernel alive.',
                'Today  Exponential (the 6.0 line) is that kernel, carried forward by 7x and the community: PHP 8.5,',
                '       new database engines, Velocity, Exponential Layouts, and this installer.',
            ])],
            ['title' => 'License', 'lines' => self::para([
                'Exponential and this installer are free software under the GNU General Public License, version 2',
                'or (at your option) any later version. Every library listed under Credits keeps its own license.',
            ])],
            ['title' => 'Site packages of the setup wizard', 'lines' => $site],
            ['title' => 'Links', 'lines' => $links],
        ];
    }

    /**
     * @param array{installer?:array{packages?:list<array<string,string>>,contributors?:list<string>},kernel?:array{packages?:list<array<string,string>>,contributors?:list<string>}} $data src/Ui/credits.json
     * @return list<array{title:string,lines:list<string>}>
     */
    public static function credits(array $data): array
    {
        $pkg = static function (array $list): array {
            $out = [];
            foreach ($list as $p) {
                $out[] = sprintf('%-40s %-18s %s', $p['name'] ?? '', $p['license'] ?? '', $p['description'] ?? '');
            }
            return $out === [] ? ['(not listed in this build)'] : $out;
        };
        $names = static function (array $list): array {
            return $list === [] ? ['(not listed in this build)'] : [implode(', ', $list) . '.'];
        };
        return [
            ['title' => 'Thank you', 'lines' => self::para([
                'Exponential is 25+ years of work by a great many people. These pages name as many of them as we can:',
                'the people who wrote it, the companies that carried it, and the free software it is built on. If a',
                'name is missing, it is a mistake, not a choice: tell us on GitHub and we add it.',
            ])],
            ['title' => 'The Exponential Foundation and 7x', 'lines' => self::para([
                '7x (se7enx.com) maintains Exponential today: the 6.0 kernel, PHP 8.5 support, the database drivers,',
                'Velocity, Exponential Layouts, the package server, the documentation and this installer. The',
                'Exponential Foundation looks after the project\'s openness: GPL code, public releases, open packages.',
            ])],
            ['title' => 'CJW Network', 'lines' => self::para([
                'CJW Network gave the community cjw_newsletter, the CJW multisite package (cjw_multisite in the',
                'site package list) and years of extensions, fixes and know-how around multisite installations.',
            ])],
            ['title' => 'eZ Systems and the original authors', 'lines' => self::para([
                'eZ Systems created eZ Publish in 1999 and developed its kernel for well over a decade. The kernel,',
                'the template language, the content model and the setup wizard Exponential still uses were theirs.',
                'Their engineers appear among the contributors below, from the history of the kernel\'s repository.',
            ])],
            ['title' => 'The community', 'lines' => self::para([
                'Extension authors, translators, people who answered questions on the forums for twenty years,',
                'and everyone who reported a bug: the share site (share.exponential.earth) and the awesome list keep',
                'their work findable.',
            ])],
            ['title' => 'Contributors to the kernel (git history, by commits)', 'lines' => $names($data['kernel']['contributors'] ?? [])],
            ['title' => 'Contributors to the installer', 'lines' => $names($data['installer']['contributors'] ?? [])],
            ['title' => 'Built on', 'lines' => [
                'PHP (PHP License 3.01)        the language of the kernel and this installer',
                'Composer (MIT)                the dependency manager every Exponential install is resolved with',
                'SQLite (public domain), MySQL / MariaDB (GPL), PostgreSQL (PostgreSQL License)',
                'minisign (ISC) and libsodium (ISC)   the signatures every download of this installer is checked with',
                'Apache httpd, nginx, Caddy, FrankenPHP, OpenLiteSpeed, IIS   the web servers it can set up',
            ]],
            ['title' => 'Libraries of this installer (composer.lock)', 'lines' => $pkg($data['installer']['packages'] ?? [])],
            ['title' => 'Libraries of the Exponential kernel (composer.lock)', 'lines' => $pkg($data['kernel']['packages'] ?? [])],
        ];
    }

    /**
     * Wraps one line to a width. A row in columns ("1999   text", "name   license   text") continues under its last
     * column; a paragraph continues at its start.
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $hang = preg_match('/^(.*\S\s{2,})\S/U', $text, $m) && mb_strlen($m[1]) < $width / 2 ? mb_strlen($m[1]) : 0;
        if (mb_strlen($text) <= $width) {
            return [$text];
        }
        $head = mb_substr($text, 0, $hang);
        $parts = explode("\n", wordwrap(mb_substr($text, $hang), max(10, $width - $hang), "\n", true));
        $out = [];
        foreach ($parts as $i => $p) {
            $out[] = ($i === 0 ? $head : str_repeat(' ', $hang)) . $p;
        }
        return $out;
    }

    /** @param list<string> $lines @return list<string> one paragraph (the view wraps it to the width) */
    private static function para(array $lines): array
    {
        return [implode(' ', array_map('trim', $lines))];
    }

    /** @param list<string> $lines @return list<string> rows whose indented continuation lines join their row */
    private static function rows(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            if ($out !== [] && str_starts_with($l, '       ')) {
                $out[count($out) - 1] .= ' ' . trim($l);
            } else {
                $out[] = $l;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> src/Ui/credits.json, or an empty set when it is missing */
    public static function creditsData(): array
    {
        $data = json_decode((string) @file_get_contents(__DIR__ . '/credits.json'), true);
        return is_array($data) ? $data : [];
    }
}
