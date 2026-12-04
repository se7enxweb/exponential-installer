<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Sign;

use Exponential\Installer\Sign\Minisign;
use Exponential\Installer\Sign\SignatureError;
use PHPUnit\Framework\TestCase;

final class MinisignTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $pair = Minisign::generate();
        $sig = Minisign::sign("hello\n", $pair['secret'], 'channel=stable version=1');
        self::assertSame('channel=stable version=1', Minisign::verify("hello\n", $sig, $pair['public']));
        self::assertMatchesRegularExpression('/^[0-9A-F]{16}$/', Minisign::keyIdHex($pair['public']));
    }

    public function testTamperedDataWrongKeyAndTrustedCommentAreRefused(): void
    {
        $pair = Minisign::generate();
        $other = Minisign::generate();
        $sig = Minisign::sign('data', $pair['secret'], 'c=1');
        foreach ([
            ['datA', $sig, $pair['public']],
            ['data', $sig, $other['public']],
            ['data', str_replace('trusted comment: c=1', 'trusted comment: c=2', $sig), $pair['public']],
        ] as [$data, $s, $pk]) {
            try {
                Minisign::verify($data, $s, $pk);
                self::fail('accepted a bad signature');
            } catch (SignatureError) {
                self::assertTrue(true);
            }
        }
    }

    public function testTheShippedPublicKeyParses(): void
    {
        $text = (string) file_get_contents(dirname(__DIR__, 3) . '/keys/minisign.pub');
        self::assertSame(16, strlen(Minisign::keyIdHex($text)));
    }

    /** Vectors made by the minisign tool in CI (tests/fixtures/minisign/): our verify accepts them. */
    public function testVerifiesSignaturesOfTheMinisignTool(): void
    {
        $dir = dirname(__DIR__, 2) . '/fixtures/minisign';
        if (!is_file("$dir/tool.pub")) {
            self::markTestSkipped('no minisign tool vectors (CI makes them)');
        }
        $trusted = Minisign::verify((string) file_get_contents("$dir/data.txt"), (string) file_get_contents("$dir/data.txt.minisig"), (string) file_get_contents("$dir/tool.pub"));
        self::assertNotSame('', $trusted);
    }
}
