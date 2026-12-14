<?php

namespace Fleetbase\Solid\Tests\Unit;

use Fleetbase\Solid\Services\ServerCheck;
use PHPUnit\Framework\TestCase;

/**
 * The admin's "Test connection": what each check reports for a server's discovery document.
 */
class ServerCheckTest extends TestCase
{
    private const SERVER = 'https://solid.example.test/';

    /**
     * @param array<string, mixed>|null $discovery null: no discovery document (404)
     */
    private function checker(?array $discovery, bool $reachable = true): ServerCheck
    {
        return new ServerCheck(static function (string $url) use ($discovery, $reachable): array {
            if (!$reachable) {
                throw new \RuntimeException('cURL error 7');
            }
            if (str_ends_with($url, '/.well-known/openid-configuration')) {
                return $discovery === null ? ['status' => 404, 'body' => '', 'ms' => 5] : ['status' => 200, 'body' => (string) json_encode($discovery), 'ms' => 5];
            }

            return ['status' => 200, 'body' => '', 'ms' => 12];
        });
    }

    /**
     * @param list<array{key: string, status: string}> $checks
     *
     * @return array<string, string>
     */
    private function statuses(array $checks): array
    {
        return array_column($checks, 'status', 'key');
    }

    public function testACompleteSolidProviderPassesEveryCheck(): void
    {
        $checks = $this->checker([
            'issuer'                            => self::SERVER,
            'authorization_endpoint'            => self::SERVER . '.oidc/auth',
            'registration_endpoint'             => self::SERVER . '.oidc/reg',
            'dpop_signing_alg_values_supported' => ['ES256', 'RS256'],
            'scopes_supported'                  => ['openid', 'webid', 'offline_access'],
        ])->run(self::SERVER, self::SERVER);

        $this->assertSame(['reachable' => 'pass', 'discovery' => 'pass', 'registration' => 'pass', 'dpop' => 'pass', 'refresh' => 'pass'], $this->statuses($checks));
        $this->assertSame('Answered in 12 ms.', $checks[0]['detail']);
    }

    public function testAnUnreachableServerFailsAndSkipsTheRest(): void
    {
        $checks = $this->checker(null, false)->run(self::SERVER, self::SERVER);

        $this->assertSame(['reachable' => 'fail', 'discovery' => 'skipped', 'registration' => 'skipped', 'dpop' => 'skipped', 'refresh' => 'skipped'], $this->statuses($checks));
        $this->assertStringContainsString('could not connect to ' . self::SERVER, $checks[0]['detail']);
    }

    public function testAServerWithoutDiscoveryIsNotAnIdentityProvider(): void
    {
        $checks = $this->checker(null)->run(self::SERVER, self::SERVER);

        $this->assertSame('fail', $this->statuses($checks)['discovery']);
        $this->assertStringContainsString('set it as the OIDC issuer', $checks[1]['detail']);
    }

    public function testMissingFeaturesAreReportedWithWhatHappens(): void
    {
        $checks = $this->statuses($this->checker([
            'issuer'                 => 'https://login.example.test/',
            'authorization_endpoint' => 'https://login.example.test/auth',
            'scopes_supported'       => ['openid', 'webid'],
        ])->run(self::SERVER, self::SERVER));

        $this->assertSame('warn', $checks['discovery'], 'An issuer other than the one asked for is refused at sign-in.');
        $this->assertSame('fail', $checks['registration']);
        $this->assertSame('warn', $checks['dpop']);
        $this->assertSame('warn', $checks['refresh']);
    }
}
