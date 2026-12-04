<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Proves the administrator can log in: GET the login form (session cookie, form token), POST the credentials,
 * and expect the redirect away from the login page that a successful login gives.
 */
final class AdminLogin extends BaseAction
{
    public function name(): string
    {
        return 'admin.login';
    }

    public function schema(): array
    {
        return self::object(['url' => ['type' => 'string'], 'user' => ['type' => 'string'], 'password' => ['type' => 'string']], ['url', 'user', 'password']);
    }

    public function describe(array $with): string
    {
        return "log in at {$with['url']} as {$with['user']}";
    }

    public function check(array $with, Context $context): Check
    {
        return Check::needed('log in as ' . $with['user']);
    }

    /** @param array<string,list<string>> $headers */
    private static function cookies(array $headers, array $cookies): array
    {
        foreach ($headers['set-cookie'] ?? [] as $c) {
            if (preg_match('/^([^=;]+)=([^;]*)/', $c, $m)) {
                $cookies[$m[1]] = $m[2];
            }
        }
        return $cookies;
    }

    public function apply(array $with, Context $context): Outcome
    {
        $context->journal->secret($with['password']);
        $form = $context->http->request('GET', $with['url'], null, [], ['follow' => false]);
        if ($form['status'] !== 200) {
            throw new StepFailed("The login form answered {$form['status']}", ErrorClass::LOGIN);
        }
        $cookies = self::cookies($form['headers'], []);
        $fields = ['Login' => $with['user'], 'Password' => $with['password'], 'LoginButton' => 'Login', 'RedirectURI' => ''];
        if (preg_match('/name="ezxform_token"\s+value="([^"]+)"/', $form['body'], $m) || preg_match('/value="([^"]+)"\s+name="ezxform_token"/', $form['body'], $m)) {
            $fields['ezxform_token'] = html_entity_decode($m[1]);
        }
        $r = $context->http->request('POST', $with['url'], http_build_query($fields), ['Content-Type' => 'application/x-www-form-urlencoded'], ['follow' => false, 'cookies' => $cookies]);
        $location = $r['headers']['location'][0] ?? '';
        if (in_array($r['status'], [301, 302, 303], true) && !str_contains($location, 'user/login')) {
            return new Outcome('logged in (' . $r['status'] . ')');
        }
        if ($r['status'] === 200 && !preg_match('/name="Password"/', $r['body'])) {
            return new Outcome('logged in');
        }
        throw new StepFailed("The administrator login was refused (answer {$r['status']})", ErrorClass::LOGIN);
    }
}
