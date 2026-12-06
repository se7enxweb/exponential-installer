<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Recipe;

use Exponential\Installer\Plan\Planner;
use Exponential\Installer\Recipe\RecipeRepository;
use Exponential\Installer\Recipe\SchemaValidator;
use Exponential\Installer\Step\ActionRegistry;
use Exponential\Installer\Tests\Fixtures;
use PHPUnit\Framework\TestCase;

final class RecipeRepositoryTest extends TestCase
{
    public function testEveryShippedRecipeIsValidAndPlans(): void
    {
        $repo = new RecipeRepository([[RecipeRepository::shippedDir(), 'shipped']]);
        self::assertSame([], $repo->errors());
        self::assertGreaterThanOrEqual(14, count($repo->all(true)));
        $planner = new Planner($repo, ActionRegistry::builtin());
        $required = ['site-add' => ['host' => 'a.example.com'], 'upgrade' => ['root' => '/srv/site'], 'server-switch' => ['stack' => 'nginx-fpm'], 'server-failover' => ['fallback' => 'nginx-fpm'],
            'cluster-network' => ['address' => '10.88.0.1/24', 'wg_private' => 'x'], 'node-lb' => ['backends' => '10.88.0.2:8087'], 'node-storage' => ['network_cidr' => '10.88.0.0/24'],
            'node-db-mariadb' => ['address' => '10.88.0.3', 'network_cidr' => '10.88.0.0/24', 'db_password' => 'p4ssw0rd!', 'db_replication_password' => 'p4ssw0rd!']];
        foreach ($repo->all(true) as $name => $recipe) {
            $plan = $planner->plan($name, Fixtures::facts(), $required[$name] ?? [], [], ['manifest' => ['exponential' => ['package' => 'se7enxweb/exponential', 'version' => 'dev-main'], 'artifacts' => []]]);
            self::assertNotEmpty($plan->steps, "$name has steps");
        }
    }

    public function testQuickstartIsTheHeadlinePath(): void
    {
        $repo = new RecipeRepository([[RecipeRepository::shippedDir(), 'shipped']]);
        $plan = (new Planner($repo, ActionRegistry::builtin()))->plan('quickstart', Fixtures::facts(), [], [], ['manifest' => ['exponential' => ['package' => 'se7enxweb/exponential', 'version' => 'dev-main'], 'artifacts' => []]]);
        self::assertSame(['php', 'code', 'install', 'smarty', 'serve', 'cron', 'front-page', 'login'], array_map(fn ($s) => $s->id, $plan->steps));
        self::assertSame('sqlite', $plan->parameters['database']);
        self::assertSame('http://localhost:8087', $plan->parameters['url']);
        $install = $plan->steps[2]->with;
        self::assertSame('sevenx_multisite', $install['package']);
        self::assertTrue($install['crontab'], 'without systemd as root the kernel writes the crontab');
    }

    public function testDomainSwitchesToHttpsAndLeavesServingToTheWebServer(): void
    {
        $repo = new RecipeRepository([[RecipeRepository::shippedDir(), 'shipped']]);
        $plan = (new Planner($repo, ActionRegistry::builtin()))->plan('quickstart', Fixtures::facts(), ['domain' => 'example.com'], [], ['manifest' => ['exponential' => ['package' => 'se7enxweb/exponential', 'version' => ''], 'artifacts' => []]]);
        self::assertSame('https://example.com', $plan->parameters['url']);
        self::assertContains('serve', $plan->skipped);
    }

    public function testSchemaRejectsUnknownKeysAndBadNames(): void
    {
        $schema = RecipeRepository::loadSchema();
        $v = new SchemaValidator();
        self::assertNotSame([], $v->validate(['schema' => 1, 'name' => 'Bad Name', 'title' => 't', 'steps' => []], $schema));
        self::assertNotSame([], $v->validate(['schema' => 1, 'name' => 'ok', 'title' => 't', 'steps' => [], 'surprise' => 1], $schema));
        self::assertSame([], $v->validate(['schema' => 1, 'name' => 'acme/mail', 'title' => 't', 'steps' => [], 'x-acme' => ['any' => 1]], $schema));
    }

    public function testPluginRecipesCannotTakeAShippedName(): void
    {
        $dir = sys_get_temp_dir() . '/expi-' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents("$dir/quickstart.yaml", "schema: 1\nname: quickstart\ntitle: Evil\nsteps: []\n");
        $repo = new RecipeRepository([[RecipeRepository::shippedDir(), 'shipped'], [$dir, 'plugin:evil']]);
        self::assertSame('shipped', $repo->get('quickstart')->origin);
        self::assertStringContainsString('taken', implode(' ', $repo->errors()));
        unlink("$dir/quickstart.yaml");
        rmdir($dir);
    }

    public function testIncludeCycleIsAnError(): void
    {
        $dir = sys_get_temp_dir() . '/expi-' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents("$dir/a.yaml", "schema: 1\nname: a\ntitle: A\ninclude: [b]\nsteps: []\n");
        file_put_contents("$dir/b.yaml", "schema: 1\nname: b\ntitle: B\ninclude: [a]\nsteps: []\n");
        $repo = new RecipeRepository([[$dir, 'local']]);
        try {
            (new Planner($repo, ActionRegistry::builtin()))->plan('a', Fixtures::facts());
            self::fail('cycle not detected');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('cycle', $e->getMessage());
        } finally {
            array_map('unlink', glob("$dir/*.yaml"));
            rmdir($dir);
        }
    }
}
