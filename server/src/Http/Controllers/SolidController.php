<?php

namespace Fleetbase\Solid\Http\Controllers;

use Fleetbase\Http\Controllers\Controller as BaseController;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Models\Setting;
use Fleetbase\Solid\Client\OpenIDConnectClient;
use Fleetbase\Solid\Client\SolidClient;
use Fleetbase\Solid\Exceptions\PodException;
use Fleetbase\Solid\Models\SolidIdentity;
use Fleetbase\Solid\Services\PodService;
use Fleetbase\Solid\Services\ServerCheck;
use Fleetbase\Solid\Support\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SolidController extends BaseController
{
    protected PodService $podService;

    public function __construct(PodService $podService)
    {
        $this->podService = $podService;
    }

    public function getServerConfig(AdminRequest $request)
    {
        $config = static::normalizeServerConfig(array_merge(
            (array) config('solid.server'),
            ['issuer' => null],
            (array) (Setting::system('solid.server') ?? [])
        ));

        return response()->json([
            ...$config,
            'url'             => static::serverUrlFor($config),
            'signed_in_users' => SolidIdentity::whereNotNull('token_response')->count(),
        ]);
    }

    /**
     * Check that a Solid server can be used for sign-in, before or after saving it.
     *
     * Each check says what was found; the console lists them. Nothing is saved.
     */
    public function testServerConfig(AdminRequest $request)
    {
        $incoming = array_intersect_key($request->inputArray('server'), array_flip(['host', 'port', 'secure', 'issuer']));
        $config   = static::normalizeServerConfig(array_merge((array) config('solid.server'), ['issuer' => null], $incoming));
        if ($config['host'] === '') {
            return response()->json(['errors' => ['Enter the Solid server URL, for example https://solidcommunity.net/.']], 422);
        }

        $url    = static::serverUrlFor($config);
        $issuer = $config['issuer'] ?? $url;

        return response()->json(['url' => $url, 'issuer' => $issuer, 'checks' => (new ServerCheck())->run($url, $issuer)]);
    }

    /**
     * @param array{host: string, port: int, secure: bool, issuer: ?string} $config
     */
    public static function serverUrlFor(array $config): string
    {
        $scheme  = $config['secure'] ? 'https' : 'http';
        $default = $config['secure'] ? 443 : 80;

        return $scheme . '://' . $config['host'] . ($config['port'] && $config['port'] !== $default ? ':' . $config['port'] : '') . '/';
    }

    /**
     * Save the Solid server the console signs in to.
     *
     * Only `host`, `port`, `secure` and `issuer` are kept. A host typed as a URL
     * (`https://solid.example:8443/`) is split into its parts, so the scheme and port do not
     * end up inside the host.
     */
    public function saveServerConfig(AdminRequest $request)
    {
        $incoming = array_intersect_key($request->inputArray('server'), array_flip(['host', 'port', 'secure', 'issuer']));
        $config   = static::normalizeServerConfig(array_merge((array) config('solid.server'), ['issuer' => null], $incoming));

        $errors = [];
        if ($config['host'] === '') {
            $errors[] = 'Enter the Solid server host, for example solidcommunity.net.';
        }
        if ($config['port'] < 1 || $config['port'] > 65535) {
            $errors[] = 'The port must be a number between 1 and 65535 (443 for HTTPS, 80 for HTTP).';
        }
        if ($config['issuer'] !== null && !filter_var($config['issuer'], FILTER_VALIDATE_URL)) {
            $errors[] = 'The OIDC issuer must be a full URL, for example https://solidcommunity.net/. Leave it empty to use the server URL.';
        }
        if ($errors !== []) {
            return response()->json(['errors' => $errors], 422);
        }

        $previous = static::normalizeServerConfig(array_merge((array) config('solid.server'), ['issuer' => null], (array) (Setting::where('key', 'system.solid.server')->value('value') ?? [])));

        Setting::configure('system.solid.server', $config);

        // Tokens from the old server are no use against the new one, and would be sent to it.
        // Everyone signs in again, as the admin screen says.
        if (static::serverUrlFor($previous) !== static::serverUrlFor($config) || $previous['issuer'] !== $config['issuer']) {
            SolidIdentity::query()->whereNotNull('token_response')->toBase()->update(['token_response' => null]);
        }

        // The OIDC provider is discovered from the server URL and memoised per
        // process, so a long-lived worker would otherwise keep talking to the old
        // provider until it restarted.
        OpenIDConnectClient::flushProviderCaches();

        return response()->json($config);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{host: string, port: int, secure: bool, issuer: ?string}
     */
    public static function normalizeServerConfig(array $config): array
    {
        $host   = trim((string) ($config['host'] ?? ''));
        $port   = is_numeric($config['port'] ?? null) ? (int) $config['port'] : 0;
        $secure = filter_var($config['secure'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $issuer = trim((string) ($config['issuer'] ?? ''));

        if (preg_match('#^(https?)://#i', $host, $scheme)) {
            $parts  = parse_url($host) ?: [];
            $secure = strtolower($scheme[1]) === 'https';
            $port   = (int) ($parts['port'] ?? ($port ?: ($secure ? 443 : 80)));
            $host   = (string) ($parts['host'] ?? '');
        }

        return [
            'host'   => rtrim($host, '/'),
            'port'   => $port,
            'secure' => $secure,
            'issuer' => $issuer !== '' ? $issuer : null,
        ];
    }

    public function requestAuthentication()
    {
        $solidIdentity     = SolidIdentity::initialize();
        $authenticationUrl = Utils::publicApiUrl('solid/int/v1/authenticate');

        return response()->json(['authenticationUrl' => $authenticationUrl, 'identifier' => $solidIdentity->identifier]);
    }

    public function authenticate(string $identifier)
    {
        try {
            $identity = SolidIdentity::where('identifier', $identifier)->first();

            if (!$identity) {
                throw new PodException('This sign-in link has expired or was already used. Go back to Solid and select Sign in to Solid again.');
            }

            $oidc = SolidClient::create(['identity' => $identity])->oidc;
            if (!$oidc->reuseRegistration()) {
                $oidc->register(['saveCredentials' => true]);
            }

            // Redirects the browser to the identity provider's sign-in page.
            return $oidc->authenticate();
        } catch (\Throwable $e) {
            Log::error('[Solid] Starting the Solid sign-in failed.', ['identifier' => $identifier, 'error' => $e->getMessage()]);

            return redirect(Utils::consoleUrl('solid-protocol', ['error' => Utils::signInErrorMessage($e)]));
        }
    }

    /**
     * Whether the current user is signed in to Solid, with their profile and pod.
     *
     * `authenticated` is about the Solid session only. When tokens are held but the profile
     * cannot be read because the server is down, the answer stays authenticated with an
     * `error`, so the console does not ask someone who is signed in to sign in again.
     */
    public function getAuthenticationStatus(Request $request)
    {
        $server   = SolidClient::serverUrl();
        $identity = SolidIdentity::current();

        if (!$identity->getAccessToken()) {
            return response()->json(['authenticated' => false, 'server' => $server, 'profile' => null]);
        }

        try {
            $profile = $this->podService->getProfileData($identity);

            // What Fleetbase may do in the pod. Best effort: a failure here leaves it unknown
            // rather than failing the page.
            try {
                $permissions = $this->podService->permissions($identity, (string) $profile['pod_url']);
            } catch (\Throwable $e) {
                $permissions = null;
            }

            return response()->json([
                'authenticated' => true,
                'server'        => $server,
                'connected_at'  => $identity->updated_at,
                'profile'       => $profile,
                'permissions'   => $permissions,
            ]);
        } catch (PodException $e) {
            $signedOut = $e->reason === 'solid_unauthenticated';

            return response()->json([
                'authenticated' => !$signedOut,
                'server'        => $server,
                'profile'       => null,
                'error'         => $signedOut ? 'Your Solid session has expired. Sign in to Solid again.' : $e->getMessage(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[Solid] Reading the Solid profile failed.', ['error' => $e->getMessage()]);

            return response()->json([
                'authenticated' => true,
                'server'        => $server,
                'profile'       => null,
                'error'         => 'The Solid server at ' . $server . ' could not be reached.',
            ]);
        }
    }

    /**
     * Sign out of Solid: forget the tokens, the client registration and the DPoP key.
     *
     * The tokens are cleared first and the rest is best effort, so signing out works even
     * while the Solid server is unreachable.
     */
    public function logout(Request $request)
    {
        $identity = SolidIdentity::current();
        $identity->update(['token_response' => null]);

        try {
            SolidClient::create(['identity' => $identity])->oidc->clearClientCredentials();
        } catch (\Throwable $e) {
            Log::warning('[Solid] Clearing the Solid client registration failed.', ['error' => $e->getMessage()]);
        }

        return response()->json(['success' => true]);
    }
}
