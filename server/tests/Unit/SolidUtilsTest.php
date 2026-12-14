<?php

namespace Fleetbase\Solid\Tests\Unit;

use Fleetbase\Solid\Exceptions\PodException;
use Fleetbase\Solid\Support\Utils;
use Fleetbase\Solid\Tests\Support\OidcTestCase;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

/**
 * URLs the browser and the identity provider are sent to, and the sign-in error messages.
 */
class SolidUtilsTest extends OidcTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!Container::getInstance()->bound('config')) {
            Container::getInstance()->instance('config', new Repository([]));
        }
    }

    public function testPublicApiUrlsKeepTheApiPortFromAppUrl(): void
    {
        Container::getInstance()->make('config')->set('app.url', 'http://localhost:8000/');

        $this->assertSame('http://localhost:8000/solid/int/v1/authenticate', Utils::publicApiUrl('solid/int/v1/authenticate'));
        $this->assertSame('http://localhost:8000/solid/int/v1/oidc/complete-registration/abc?x=1', Utils::publicApiUrl('/solid/int/v1/oidc/complete-registration/abc', ['x' => 1]));
    }

    public function testAnUnreachableServerExplainsWhatToCheck(): void
    {
        $message = Utils::signInErrorMessage(new \RuntimeException('GET http://solid.test:3000/.well-known/openid-configuration failed: cURL error 7: Failed to connect'), 'http://solid.test:3000/');

        $this->assertStringContainsString('could not reach the Solid server at http://solid.test:3000/', $message);
        $this->assertStringContainsString('Solid Server Config', $message);
        $this->assertStringNotContainsString('cURL', $message);
    }

    public function testMessagesWrittenForTheUserPassThrough(): void
    {
        $this->assertSame('Sign in again.', Utils::signInErrorMessage(new PodException('Sign in again.')));
        $this->assertSame('Signing in to Solid failed: access_denied', Utils::signInErrorMessage(new \RuntimeException('access_denied')));
    }
}
