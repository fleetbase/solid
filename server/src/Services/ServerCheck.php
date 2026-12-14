<?php

namespace Fleetbase\Solid\Services;

use Fleetbase\Solid\Client\OpenIDConnectClient;
use Illuminate\Support\Facades\Http;

/**
 * Checks a Solid server before an administrator saves it: can Fleetbase reach it, and does it
 * offer what Fleetbase's sign-in needs (OpenID discovery, dynamic client registration, DPoP,
 * refresh tokens).
 *
 * Each check is `pass`, `warn` (sign-in may still work), `fail` or `skipped` (an earlier check
 * failed), with a sentence saying what was found and, when it is not a pass, what to do.
 */
class ServerCheck
{
    /** @var \Closure(string): array{status: int, body: string, ms: int} */
    private \Closure $get;

    /**
     * @param (\Closure(string): array{status: int, body: string, ms: int})|null $get fetches a URL; the default uses Laravel's HTTP client
     */
    public function __construct(?\Closure $get = null)
    {
        $this->get = $get ?? static function (string $url): array {
            $started  = microtime(true);
            $response = Http::timeout(10)->withOptions(['verify' => OpenIDConnectClient::shouldVerifyTls()])->get($url);

            return ['status' => $response->status(), 'body' => $response->body(), 'ms' => (int) round((microtime(true) - $started) * 1000)];
        };
    }

    /**
     * @return list<array{key: string, label: string, status: string, detail: string}>
     */
    public function run(string $serverUrl, string $issuer): array
    {
        $checks = [];

        try {
            $root     = ($this->get)($serverUrl);
            $checks[] = $this->check('reachable', 'Server reachable', 'pass', 'Answered in ' . $root['ms'] . ' ms.');
        } catch (\Throwable $e) {
            $checks[] = $this->check('reachable', 'Server reachable', 'fail', 'Fleetbase could not connect to ' . $serverUrl . '. Check the URL, and that the server is running and reachable from the Fleetbase API.');

            return $this->skipRest($checks);
        }

        $discoveryUrl = rtrim($issuer, '/') . '/.well-known/openid-configuration';
        $config       = null;
        try {
            $discovery = ($this->get)($discoveryUrl);
            $decoded   = $discovery['status'] === 200 ? json_decode($discovery['body'], true) : null;
            $config    = is_array($decoded) && isset($decoded['authorization_endpoint']) ? $decoded : null;
        } catch (\Throwable $e) {
            $config = null;
        }

        if ($config === null) {
            $checks[] = $this->check('discovery', 'Sign-in supported', 'fail', 'No OpenID configuration at ' . $discoveryUrl . '. This is not a Solid identity provider, or users sign in at another address: set it as the OIDC issuer.');

            return $this->skipRest($checks);
        }

        $found = is_string($config['issuer'] ?? null) ? $config['issuer'] : '';
        if (rtrim($found, '/') !== rtrim($issuer, '/')) {
            $checks[] = $this->check('discovery', 'Sign-in supported', 'warn', 'The server says its issuer is ' . ($found ?: 'not set') . ', not ' . $issuer . '. Set the OIDC issuer to ' . ($found ?: 'the right address') . ', or sign-in will be refused.');
        } else {
            $checks[] = $this->check('discovery', 'Sign-in supported', 'pass', 'OpenID configuration found; issuer ' . $found . '.');
        }

        $checks[] = is_string($config['registration_endpoint'] ?? null)
            ? $this->check('registration', 'Fleetbase can register itself', 'pass', 'The server accepts dynamic client registration.')
            : $this->check('registration', 'Fleetbase can register itself', 'fail', 'The server does not accept dynamic client registration, which Fleetbase needs to sign users in.');

        $dpop     = is_array($config['dpop_signing_alg_values_supported'] ?? null) ? $config['dpop_signing_alg_values_supported'] : [];
        $checks[] = in_array('RS256', $dpop, true)
            ? $this->check('dpop', 'DPoP supported', 'pass', 'Tokens are bound to Fleetbase\'s key, as Solid requires.')
            : $this->check('dpop', 'DPoP supported', 'warn', $dpop === []
                ? 'The server does not advertise DPoP. Solid servers must support it, so sign-in may fail.'
                : 'The server does not list RS256 for DPoP, the algorithm Fleetbase signs with. Sign-in may fail.');

        $scopes = is_array($config['scopes_supported'] ?? null) ? $config['scopes_supported'] : null;
        if ($scopes === null) {
            $checks[] = $this->check('refresh', 'Refresh tokens', 'warn', 'The server does not list its scopes, so it is not known whether users stay signed in.');
        } elseif (in_array('offline_access', $scopes, true)) {
            $checks[] = $this->check('refresh', 'Refresh tokens', 'pass', 'offline_access is offered, so users stay signed in.');
        } else {
            $checks[] = $this->check('refresh', 'Refresh tokens', 'warn', 'offline_access is not offered: users are signed out of Solid when their access token expires, usually after an hour.');
        }

        return $checks;
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string}
     */
    private function check(string $key, string $label, string $status, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => $detail];
    }

    /**
     * @param list<array{key: string, label: string, status: string, detail: string}> $checks
     *
     * @return list<array{key: string, label: string, status: string, detail: string}>
     */
    private function skipRest(array $checks): array
    {
        $all  = ['reachable' => 'Server reachable', 'discovery' => 'Sign-in supported', 'registration' => 'Fleetbase can register itself', 'dpop' => 'DPoP supported', 'refresh' => 'Refresh tokens'];
        $done = array_column($checks, 'key');
        foreach ($all as $key => $label) {
            if (!in_array($key, $done, true)) {
                $checks[] = $this->check($key, $label, 'skipped', 'Not checked: an earlier check failed.');
            }
        }

        return $checks;
    }
}
