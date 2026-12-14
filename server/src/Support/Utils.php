<?php

namespace Fleetbase\Solid\Support;

use Fleetbase\Solid\Client\SolidClient;
use Fleetbase\Solid\Exceptions\PodException;
use Fleetbase\Support\Utils as FleetbaseUtils;
use GuzzleHttp\Exception\ConnectException;

class Utils extends FleetbaseUtils
{
    /**
     * A URL on this API that the user's browser or the Solid server is sent to: the OIDC
     * redirect URI and the sign-in start URL.
     *
     * Built from APP_URL, as core's own OAuth server does. `url()` takes the host from the
     * current request, which behind a proxy that rewrites Host (a local docker setup, a
     * console dev proxy) yields a URL without the API's port, and the identity provider then
     * redirects to the wrong place. Falls back to `apiUrl()` when APP_URL is not set.
     *
     * @param array<string, mixed> $query
     */
    public static function publicApiUrl(string $path, array $query = []): string
    {
        $appUrl = config('app.url');
        $base   = rtrim(is_string($appUrl) ? $appUrl : '', '/');
        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            return static::apiUrl($path, $query);
        }

        $url = $base . '/' . ltrim($path, '/');

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    /**
     * The message shown in the console when signing in to Solid fails.
     *
     * A server that cannot be reached is reported with what to check, instead of the raw
     * cURL error. Messages this package writes for the user (PodException) and messages
     * from the identity provider pass through unchanged.
     */
    public static function signInErrorMessage(\Throwable $e, ?string $serverUrl = null): string
    {
        if ($e instanceof PodException) {
            return $e->getMessage();
        }

        $message = $e->getMessage();
        if ($e instanceof ConnectException || preg_match('/cURL error (6|7|28|35|60)\b/', $message)) {
            return sprintf(
                'Fleetbase could not reach the Solid server at %s. Check that the server is running, and that the host, port and HTTPS setting under Admin, Solid Protocol, Solid Server Config are right.',
                $serverUrl ?? SolidClient::serverUrl()
            );
        }

        return 'Signing in to Solid failed: ' . $message;
    }

    public static function getSolidServerUrl(): string
    {
        return SolidClient::serverUrl();
    }
}
