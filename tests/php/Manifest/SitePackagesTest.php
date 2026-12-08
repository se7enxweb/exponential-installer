<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Manifest;

use Exponential\Installer\Console\Command\InstallCommand;
use Exponential\Installer\Manifest\SitePackages;
use PHPUnit\Framework\TestCase;

/** The site packages come from the wizard's package index, never from a list in the installer. */
final class SitePackagesTest extends TestCase
{
    private const INDEX = <<<'XML'
<?xml version="1.0"?>
<packages vendor="7x">
  <package name="sevenx_multisite_democontent" type="contentobject" url="https://p.example/sevenx_multisite_democontent.ezpkg"/>
  <package name="sevenx_multisite" version="6.0-15-stable" type="site" summary="7x MultiSite Default Installation" description="d" url="https://p.example/sevenx_multisite.ezpkg" thumbnail_url="https://p.example/thumbnails/sevenx_multisite.png"/>
  <package name="sevenx_multisite_react" type="site" summary="7x MultiSite Default Installation (React media design)" url="https://p.example/r.ezpkg" thumbnail_url="https://p.example/thumbnails/r.png"/>
  <package name="cjw_multisite" type="site" summary="CJW Multisite"/>
  <package name="ezwebin_site" type="site" summary="Website Interface"/>
  <package name="ezflow_site" type="site" summary="eZ Flow"/>
  <package name="ezdemo_site" type="site" summary="Exponential Demo Site"/>
  <package name="plain_site" type="site" summary="Plain site"/>
  <package name="../evil" type="site" summary="not a package name"/>
  <package name="ezwebin_design_blue" type="sitestyle"/>
</packages>
XML;

    public function testParsesEverySitePackageWithSummaryAndThumbnail(): void
    {
        $list = SitePackages::parse(self::INDEX);
        self::assertSame(['sevenx_multisite', 'sevenx_multisite_react', 'cjw_multisite', 'ezwebin_site', 'ezflow_site', 'ezdemo_site', 'plain_site'],
            array_column($list, 'name'));
        self::assertSame('7x MultiSite Default Installation (React media design)', $list[1]['summary']);
        self::assertSame('https://p.example/thumbnails/sevenx_multisite.png', $list[0]['thumbnail']);
        self::assertSame([], SitePackages::parse('not xml'));
    }

    public function testIndexOfTheVersionThenTheNewest(): void
    {
        self::assertSame(['https://s.example/6.0/6.0.7/index.xml', 'https://s.example/6.0/' . SitePackages::NEWEST_FOLDER . '/index.xml'],
            SitePackages::indexUrls('6.0.7', 'https://s.example/6.0'));
        self::assertSame(['https://s.example/6.0/' . SitePackages::NEWEST_FOLDER . '/index.xml'], SitePackages::indexUrls('dev-main', 'https://s.example/6.0/'));
    }

    public function testAChoiceOutsideTheIndexIsRefusedWithTheList(): void
    {
        $list = SitePackages::parse(self::INDEX);
        SitePackages::check('ezdemo_site', $list);
        SitePackages::check('anything', []);   // no index (offline): passed on as given
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no site package .nope.*sevenx_multisite_react.*plain_site/');
        SitePackages::check('nope', $list);
    }

    public function testTheCustomQuestionOffersTheIndex(): void
    {
        $def = InstallCommand::packageChoice(['type' => 'string', 'default' => 'sevenx_multisite', 'prompt' => 'Site package'], SitePackages::parse(self::INDEX));
        self::assertSame('choice', $def['type']);
        self::assertContains('sevenx_multisite_react', $def['choices']);
        self::assertSame('cjw_multisite - CJW Multisite', $def['labels']['cjw_multisite']);
        self::assertSame('sevenx_multisite', $def['default']);
        $none = InstallCommand::packageChoice(['type' => 'string', 'default' => 'sevenx_multisite'], []);
        self::assertSame('string', $none['type']);
    }
}
