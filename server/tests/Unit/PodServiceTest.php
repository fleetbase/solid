<?php

namespace Fleetbase\Solid\Tests\Unit;

use Fleetbase\Solid\Exceptions\PodException;
use Fleetbase\Solid\Models\SolidIdentity;
use Fleetbase\Solid\Services\PodService;
use Fleetbase\Solid\Tests\Support\OidcTestCase;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

/**
 * The pod browser's server side: paths, container listings, profiles and deletes, against
 * responses shaped like Community Solid Server 7's.
 */
class PodServiceTest extends OidcTestCase
{
    private const POD = 'http://solid.test:3000/fleetbase/';

    public function testAPathResolvesInsideThePod(): void
    {
        $pods = new PodService();

        $this->assertSame(self::POD, $pods->resolveUrl(self::POD, ''));
        $this->assertSame(self::POD . 'vehicles/', $pods->resolveUrl(self::POD, 'vehicles', true));
        $this->assertSame(self::POD . 'vehicles/V-1.ttl', $pods->resolveUrl(self::POD, '/vehicles//V-1.ttl'));
        $this->assertSame(self::POD . 'my%20files/', $pods->resolveUrl(self::POD, 'my files/'));
        $this->assertSame(self::POD . 'a/b/', $pods->resolveUrl(self::POD, self::POD . 'a/b/'));
    }

    public function testAPathCannotLeaveThePod(): void
    {
        $pods = new PodService();

        foreach (['../other/', 'vehicles/../../other', 'http://solid.test:3000/other/', 'https://elsewhere.test/fleetbase/'] as $path) {
            try {
                $pods->resolveUrl(self::POD, $path);
                $this->fail("{$path} was accepted");
            } catch (PodException $e) {
                $this->assertSame(422, $e->status());
            }
        }
    }

    public function testRelativePathDecodesWhatResolveUrlEncodes(): void
    {
        $pods = new PodService();

        $this->assertSame('my files/', $pods->relativePath(self::POD, $pods->resolveUrl(self::POD, 'my files/')));
    }

    public function testThePodIsTheWebIdWithoutItsProfilePath(): void
    {
        $pods = new PodService();

        $this->assertSame(self::POD, $pods->getPodUrlFromWebId(self::POD . 'profile/card#me'));
        $this->assertSame('https://alice.solidcommunity.net/', $pods->getPodUrlFromWebId('https://alice.solidcommunity.net/profile/card#me'));
        $this->assertSame('https://id.example/', $pods->getPodUrlFromWebId('https://id.example/people/alice#me'));
    }

    public function testAContainerListingReadsEveryItemWithAbsoluteUrls(): void
    {
        // CSS 7: relative IRIs, and ldp:contains spread over two statements.
        $listing = <<<'TTL'
@prefix dc: <http://purl.org/dc/terms/>.
@prefix ldp: <http://www.w3.org/ns/ldp#>.
@prefix posix: <http://www.w3.org/ns/posix/stat#>.
@prefix xsd: <http://www.w3.org/2001/XMLSchema#>.

<> a <http://www.w3.org/ns/pim/space#Storage>, ldp:Container, ldp:BasicContainer, ldp:Resource;
    dc:modified "2026-12-14T12:06:03.190Z"^^xsd:dateTime;
    ldp:contains <README>, <zeta/>.
<README> a ldp:Resource, <http://www.w3.org/ns/iana/media-types/text/markdown#Resource>;
    dc:modified "2026-12-14T12:06:03.173Z"^^xsd:dateTime;
    posix:size 1004.
<> ldp:contains <profile/>.
<profile/> a ldp:Container, ldp:BasicContainer, ldp:Resource;
    posix:mtime 1797249963.
<zeta/> a ldp:Container.
TTL;

        $items = (new PodService())->listContainer($this->identity([self::POD => $this->turtle($listing)]), self::POD, self::POD);

        $this->assertSame(['profile', 'zeta', 'README'], array_column($items, 'name'), 'folders first, then by name');
        $this->assertSame([self::POD . 'profile/', self::POD . 'zeta/', self::POD . 'README'], array_column($items, 'url'));
        $this->assertSame(['profile/', 'zeta/', 'README'], array_column($items, 'path'));
        $this->assertSame(['folder', 'folder', 'file'], array_column($items, 'type'));

        $readme = $items[2];
        $this->assertSame(1004, $readme['size']);
        $this->assertSame('text/markdown', $readme['content_type']);
        $this->assertSame('2026-12-14T12:06:03.173Z', $readme['modified_at']);
        $this->assertSame(date(DATE_ATOM, 1797249963), $items[0]['modified_at']);
    }

    public function testASolid401IsReportedAsAnExpiredSolidSessionNotAFleetbase401(): void
    {
        try {
            (new PodService())->listContainer($this->identity([self::POD => new Response(new PsrResponse(401))]), self::POD, self::POD);
            $this->fail('No exception');
        } catch (PodException $e) {
            $this->assertSame(409, $e->status());
            $this->assertSame('solid_unauthenticated', $e->reason);
        }
    }

    public function testTheProfileGivesNameStorageAndIssuer(): void
    {
        $profile = <<<'TTL'
@prefix foaf: <http://xmlns.com/foaf/0.1/>.
@prefix solid: <http://www.w3.org/ns/solid/terms#>.
@prefix pim: <http://www.w3.org/ns/pim/space#>.
@prefix vcard: <http://www.w3.org/2006/vcard/ns#>.
<#me> a foaf:Person; foaf:name "Alice"; vcard:hasEmail <mailto:alice@example.test>;
    pim:storage </storage/>; solid:oidcIssuer <http://solid.test:3000/>.
TTL;

        $data = (new PodService())->getProfileData($this->identity([self::POD . 'profile/card' => $this->turtle($profile)], self::POD . 'profile/card#me'));

        $this->assertSame('Alice', $data['name']);
        $this->assertSame('alice@example.test', $data['email']);
        $this->assertSame(['http://solid.test:3000/storage/'], $data['storage_locations']);
        $this->assertSame('http://solid.test:3000/storage/', $data['pod_url'], 'pim:storage wins over the WebID path');
        $this->assertSame('http://solid.test:3000/', $data['oidc_issuer']);
    }

    public function testAProfileWithoutStorageUsesThePodBesideTheWebId(): void
    {
        $data = (new PodService())->getProfileData($this->identity([self::POD . 'profile/card' => $this->turtle('<#me> a <http://xmlns.com/foaf/0.1/Person>.')], self::POD . 'profile/card#me'));

        $this->assertSame(self::POD, $data['pod_url']);
        $this->assertNull($data['name']);
    }

    public function testDeletingAFolderDeletesItsContentsFirst(): void
    {
        $identity = $this->identity([
            self::POD . 'a/'   => $this->turtle('@prefix ldp: <http://www.w3.org/ns/ldp#>. <> ldp:contains <x.ttl>, <b/>.'),
            self::POD . 'a/b/' => $this->turtle('@prefix ldp: <http://www.w3.org/ns/ldp#>. <> ldp:contains <y.ttl>.'),
        ]);

        $deleted = (new PodService())->delete($identity, self::POD, self::POD . 'a/');

        $this->assertSame(4, $deleted);
        $deletes = array_values(array_map(fn ($call) => $call[1], array_filter($identity->calls, fn ($call) => $call[0] === 'delete')));
        $this->assertSame([self::POD . 'a/b/y.ttl', self::POD . 'a/b/', self::POD . 'a/x.ttl', self::POD . 'a/'], $deletes);
    }

    public function testThePodRootCannotBeDeleted(): void
    {
        $this->expectException(PodException::class);

        (new PodService())->delete($this->identity([]), self::POD, self::POD);
    }

    public function testCreatingAFolderThatExistsSaysSo(): void
    {
        $identity = $this->identity([], null, ['put' => new Response(new PsrResponse(412))]);

        try {
            (new PodService())->createFolder($identity, self::POD, 'vehicles');
            $this->fail('No exception');
        } catch (PodException $e) {
            $this->assertSame(409, $e->status());
            $this->assertStringContainsString('already exists', $e->getMessage());
        }
    }

    public function testWithoutAWacAllowHeaderWritingIsAttempted(): void
    {
        $pods = new PodService();

        $this->assertTrue($pods->canWrite($this->identity([], null, ['head' => new Response(new PsrResponse(200))]), self::POD));
        $this->assertFalse($pods->canWrite($this->identity([], null, ['head' => new Response(new PsrResponse(200, ['WAC-Allow' => 'user="read",public="read"']))]), self::POD));
        $this->assertTrue($pods->canWrite($this->identity([], null, ['head' => new Response(new PsrResponse(200, ['WAC-Allow' => 'user="read append"']))]), self::POD));
    }

    public function testPermissionsAreReadFromWacAllow(): void
    {
        $pods = new PodService();

        $this->assertSame(
            ['known' => true, 'read' => true, 'write' => true, 'append' => true, 'control' => true],
            $pods->permissions($this->identity([], null, ['head' => new Response(new PsrResponse(200, ['WAC-Allow' => 'user="read write append control",public=""']))]), self::POD)
        );
        $this->assertSame(
            ['known' => false, 'read' => false, 'write' => false, 'append' => false, 'control' => false],
            $pods->permissions($this->identity([], null, ['head' => new Response(new PsrResponse(200))]), self::POD),
            'Without WAC-Allow the modes are unknown, not denied.'
        );
    }

    private function turtle(string $body): Response
    {
        return new Response(new PsrResponse(200, ['Content-Type' => 'text/turtle'], $body));
    }

    /**
     * An identity whose requests are answered from $responses (by URL) or $byMethod.
     *
     * @param array<string, Response> $responses
     * @param array<string, Response> $byMethod
     */
    private function identity(array $responses, ?string $webId = null, array $byMethod = []): SolidIdentity
    {
        return new class($responses, $webId, $byMethod) extends SolidIdentity {
            /** @var list<array{0: string, 1: string}> */
            public array $calls = [];

            public function __construct(private array $responses, private ?string $webIdValue, private array $byMethod)
            {
            }

            public function getWebId(): ?string
            {
                return $this->webIdValue;
            }

            public function request(string $method, string $uri, string|array $data = [], array $options = [])
            {
                $this->calls[] = [strtolower($method), $uri];

                return $this->byMethod[strtolower($method)]
                    ?? $this->responses[$uri]
                    ?? new Response(new PsrResponse(strtolower($method) === 'get' ? 404 : 205));
            }
        };
    }
}
