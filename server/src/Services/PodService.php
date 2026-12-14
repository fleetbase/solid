<?php

namespace Fleetbase\Solid\Services;

use EasyRdf\Graph;
use Fleetbase\Solid\Exceptions\PodException;
use Fleetbase\Solid\Models\SolidIdentity;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Reads and writes the signed-in identity's pod.
 *
 * Every path the console sends is relative to the pod root (`vehicles/`, `vehicles/V-1.ttl`).
 * resolveUrl() turns it into an absolute URL and refuses anything that would leave the pod,
 * so a crafted path cannot reach another pod on the same server.
 *
 * Containers are read as RDF (EasyRdf). The earlier regex parser only saw the first object of
 * an `ldp:contains` list and returned the relative IRIs Community Solid Server writes
 * (`<profile/>`) as if they were URLs, so folders could not be opened.
 */
class PodService
{
    public const LDP          = 'http://www.w3.org/ns/ldp#';
    public const PIM_STORAGE  = 'http://www.w3.org/ns/pim/space#storage';
    public const POSIX        = 'http://www.w3.org/ns/posix/stat#';
    public const DC_MODIFIED  = 'http://purl.org/dc/terms/modified';
    public const FOAF_NAME    = 'http://xmlns.com/foaf/0.1/name';
    public const VCARD_FN     = 'http://www.w3.org/2006/vcard/ns#fn';
    public const SOLID_ISSUER = 'http://www.w3.org/ns/solid/terms#oidcIssuer';

    /** Largest file the console previews inline, in bytes. */
    public const PREVIEW_LIMIT = 262144;

    /** @var array<string, array<string, mixed>> Profiles read in this request, by WebID. */
    private array $profiles = [];

    /**
     * The identity's WebID profile: name, email, storage locations and OIDC issuer.
     *
     * @return array{webid: string, name: ?string, email: ?string, storage_locations: list<string>, oidc_issuer: ?string, pod_url: string}
     */
    public function getProfileData(SolidIdentity $identity): array
    {
        $webId = $identity->getWebId();
        if (!$webId) {
            throw new PodException('This Solid identity has no WebID. Sign in to Solid again.', 409, 'solid_unauthenticated');
        }

        if (isset($this->profiles[$webId])) {
            return $this->profiles[$webId];
        }

        // The WebID names a person inside the profile document: fetch the document.
        $profileDoc = explode('#', $webId, 2)[0];
        $response   = $identity->request('get', $profileDoc, [], ['headers' => ['Accept' => 'text/turtle']]);

        if (!$response->successful()) {
            throw new PodException('Your Solid profile could not be read (HTTP ' . $response->status() . ').', 502);
        }

        $graph  = $this->parseTurtle($response->body(), $profileDoc);
        $person = $graph->resource($webId);

        $storage = [];
        foreach ($person->allResources('<' . self::PIM_STORAGE . '>') as $resource) {
            $storage[] = $resource->getUri();
        }

        $email = null;
        foreach (['<http://xmlns.com/foaf/0.1/mbox>', '<http://www.w3.org/2006/vcard/ns#hasEmail>'] as $property) {
            $value = $person->get($property);
            if ($value) {
                $email = preg_replace('/^mailto:/', '', (string) ($value instanceof \EasyRdf\Resource ? $value->getUri() : $value));
                break;
            }
        }

        $name   = $person->get('<' . self::FOAF_NAME . '>') ?? $person->get('<' . self::VCARD_FN . '>');
        $issuer = $person->getResource('<' . self::SOLID_ISSUER . '>');

        return $this->profiles[$webId] = [
            'webid'             => $webId,
            'name'              => $name !== null ? (string) $name : null,
            'email'             => $email,
            'storage_locations' => $storage,
            'oidc_issuer'       => $issuer?->getUri(),
            'pod_url'           => $storage[0] ?? $this->getPodUrlFromWebId($webId),
        ];
    }

    /**
     * The pod root for a WebID that does not advertise `pim:storage`.
     *
     * Community Solid Server puts the profile at `<pod>/profile/card#me`, so the pod is the
     * WebID's path with `profile/card…` removed.
     */
    public function getPodUrlFromWebId(string $webId): string
    {
        $parsed = parse_url($webId);

        if ($parsed === false || !isset($parsed['scheme'], $parsed['host'])) {
            throw new PodException("The WebID {$webId} is not a URL.", 422);
        }

        $path    = $parsed['path'] ?? '/';
        $podPath = preg_match('#/profile/card$#', $path) ? (string) preg_replace('#profile/card$#', '', $path) : '/';
        $podUrl  = $parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');

        return $podUrl . $podPath;
    }

    /**
     * Turn a pod-relative path into an absolute URL inside the pod.
     *
     * @throws PodException when the path leaves the pod
     */
    public function resolveUrl(string $podUrl, ?string $path, bool $isFolder = false): string
    {
        $podUrl = rtrim($podUrl, '/') . '/';
        $path   = trim(str_replace('\\', '/', (string) $path));

        // Accept an absolute URL only when it is inside the pod.
        if (preg_match('#^https?://#i', $path)) {
            if (!str_starts_with($path, $podUrl)) {
                throw new PodException('That location is outside your pod.', 422);
            }
            $path = substr($path, strlen($podUrl));
        }

        $trailingSlash = $isFolder || str_ends_with($path, '/');
        $segments      = [];
        foreach (explode('/', $path) as $segment) {
            $segment = rawurldecode($segment);
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new PodException('Paths cannot contain "..".', 422);
            }
            $segments[] = rawurlencode($segment);
        }

        if ($segments === []) {
            return $podUrl;
        }

        return $podUrl . implode('/', $segments) . ($trailingSlash ? '/' : '');
    }

    /**
     * The pod-relative path of a URL inside the pod.
     */
    public function relativePath(string $podUrl, string $url): string
    {
        $podUrl = rtrim($podUrl, '/') . '/';

        return str_starts_with($url, $podUrl) ? rawurldecode(substr($url, strlen($podUrl))) : $url;
    }

    /**
     * The items of a container, folders first, then by name.
     *
     * @return list<array<string, mixed>>
     */
    public function listContainer(SolidIdentity $identity, string $podUrl, string $containerUrl): array
    {
        $response = $identity->request('get', $containerUrl, [], ['headers' => ['Accept' => 'text/turtle']]);
        $this->assertSuccessful($response, 'read this folder');

        $graph     = $this->parseTurtle($response->body(), $containerUrl);
        $container = $graph->resource($containerUrl);
        $items     = [];

        foreach ($container->allResources('<' . self::LDP . 'contains>') as $resource) {
            $url      = $resource->getUri();
            $isFolder = str_ends_with($url, '/');
            $modified = $resource->get('<' . self::DC_MODIFIED . '>');
            $mtime    = $resource->get('<' . self::POSIX . 'mtime>');
            $size     = $resource->get('<' . self::POSIX . 'size>');

            $items[] = [
                'name'         => rawurldecode(basename(rtrim($url, '/'))),
                'path'         => $this->relativePath($podUrl, $url),
                'url'          => $url,
                'type'         => $isFolder ? 'folder' : 'file',
                'content_type' => $isFolder ? null : $this->mediaType($resource),
                'size'         => $size !== null ? (int) (string) $size : null,
                'modified_at'  => $modified !== null
                    ? (string) $modified
                    : ($mtime !== null ? date(DATE_ATOM, (int) (string) $mtime) : null),
            ];
        }

        usort($items, static fn (array $a, array $b): int => [$a['type'] !== 'folder', strtolower($a['name'])] <=> [$b['type'] !== 'folder', strtolower($b['name'])]);

        return $items;
    }

    /**
     * One file: metadata, and its text when it is small and textual.
     *
     * @return array<string, mixed>
     */
    public function readFile(SolidIdentity $identity, string $podUrl, string $fileUrl): array
    {
        $response = $identity->request('get', $fileUrl);
        $this->assertSuccessful($response, 'read this file');

        $contentType = trim(explode(';', (string) $response->header('Content-Type'))[0]) ?: 'application/octet-stream';
        $body        = $response->body();
        $isText      = (bool) preg_match('#^(text/|application/(ld\+json|json|xml|n-triples|n-quads|trig|sparql)|image/svg)#', $contentType);

        return [
            'name'         => rawurldecode(basename($fileUrl)),
            'path'         => $this->relativePath($podUrl, $fileUrl),
            'url'          => $fileUrl,
            'type'         => 'file',
            'content_type' => $contentType,
            'size'         => strlen($body),
            'modified_at'  => ($lastModified = $response->header('Last-Modified')) ? date(DATE_ATOM, (int) strtotime($lastModified)) : null,
            'content'      => $isText && strlen($body) <= self::PREVIEW_LIMIT ? $body : null,
            'previewable'  => $isText,
            'too_large'    => $isText && strlen($body) > self::PREVIEW_LIMIT,
        ];
    }

    /**
     * Create a folder inside $parentUrl and return its URL.
     */
    public function createFolder(SolidIdentity $identity, string $parentUrl, string $folderName): string
    {
        $parentUrl = rtrim($parentUrl, '/') . '/';
        $folderUrl = $parentUrl . rawurlencode($folderName) . '/';

        // PUT to the exact URL, so the folder gets the name the user typed. A POST with a
        // Slug lets the server pick another name when it likes, and the user would not
        // find what they created. If-None-Match keeps an existing folder untouched.
        $response = $identity->request('put', $folderUrl, '', [
            'headers' => [
                'Content-Type'  => 'text/turtle',
                'Link'          => '<' . self::LDP . 'BasicContainer>; rel="type"',
                'If-None-Match' => '*',
            ],
        ]);

        if ($response->status() === 412) {
            throw new PodException("A folder or file named \"{$folderName}\" already exists here.", 409);
        }

        $this->assertSuccessful($response, 'create the folder');

        return $folderUrl;
    }

    /**
     * Make sure a container exists (creating it is a no-op when it does).
     */
    public function ensureContainer(SolidIdentity $identity, string $containerUrl): void
    {
        $head = $identity->request('head', $containerUrl);
        if ($head->successful()) {
            return;
        }

        $response = $identity->request('put', $containerUrl, '', [
            'headers' => [
                'Content-Type' => 'text/turtle',
                'Link'         => '<' . self::LDP . 'BasicContainer>; rel="type"',
            ],
        ]);
        $this->assertSuccessful($response, 'create the folder ' . $containerUrl);
    }

    /**
     * Write a Turtle document, replacing any earlier version.
     */
    public function putTurtle(SolidIdentity $identity, string $url, string $turtle): void
    {
        $response = $identity->request('put', $url, $turtle, ['headers' => ['Content-Type' => 'text/turtle']]);
        $this->assertSuccessful($response, 'write ' . $url);
    }

    /**
     * Delete a file, or a folder with everything in it.
     *
     * A Solid server only deletes empty containers, so a folder's contents go first.
     *
     * @return int how many resources were deleted
     */
    public function delete(SolidIdentity $identity, string $podUrl, string $url, int $depth = 0): int
    {
        if (rtrim($url, '/') . '/' === rtrim($podUrl, '/') . '/') {
            throw new PodException('The pod root cannot be deleted.', 422);
        }
        if ($depth > 32) {
            throw new PodException('This folder is nested too deeply to delete from the console.', 422);
        }

        $deleted = 0;
        if (str_ends_with($url, '/')) {
            foreach ($this->listContainer($identity, $podUrl, $url) as $item) {
                $deleted += $this->delete($identity, $podUrl, $item['url'], $depth + 1);
            }
        }

        $response = $identity->request('delete', $url);
        if ($response->status() !== 404) {
            $this->assertSuccessful($response, 'delete ' . $this->relativePath($podUrl, $url));
        }

        return $deleted + 1;
    }

    /**
     * What the identity may do at $url, from the server's WAC-Allow header.
     *
     * `known` is false when the server sends no WAC-Allow (an ACP server, for instance): the
     * modes are then unknown rather than denied, and the console says so.
     *
     * @return array{known: bool, read: bool, write: bool, append: bool, control: bool}
     */
    public function permissions(SolidIdentity $identity, string $url): array
    {
        $none     = ['known' => false, 'read' => false, 'write' => false, 'append' => false, 'control' => false];
        $response = $identity->request('head', $url);
        if (!$response->successful()) {
            $this->assertSuccessful($response, 'check your access to ' . $url);
        }

        $wacAllow = $response->header('WAC-Allow');
        if (!$wacAllow || !preg_match('/user="([^"]*)"/i', $wacAllow, $matches)) {
            return $none;
        }

        $modes = preg_split('/\s+/', strtolower(trim($matches[1]))) ?: [];

        return [
            'known'   => true,
            'read'    => in_array('read', $modes, true),
            'write'   => in_array('write', $modes, true),
            'append'  => in_array('append', $modes, true) || in_array('write', $modes, true),
            'control' => in_array('control', $modes, true),
        ];
    }

    /**
     * Whether the identity may write to $url.
     *
     * A server that sends no WAC-Allow is given the benefit of the doubt: the write itself
     * will fail with a clear message if it is not allowed.
     */
    public function canWrite(SolidIdentity $identity, string $url): bool
    {
        try {
            $permissions = $this->permissions($identity, $url);
        } catch (PodException) {
            return false;
        }

        return !$permissions['known'] || $permissions['write'] || $permissions['append'];
    }

    private function mediaType(\EasyRdf\Resource $resource): ?string
    {
        foreach ($resource->allResources('rdf:type') as $type) {
            if (preg_match('#^http://www\.w3\.org/ns/iana/media-types/(.+)\#Resource$#', $type->getUri(), $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    private function parseTurtle(string $body, string $baseUri): Graph
    {
        $graph = new Graph($baseUri);

        try {
            $graph->parse($body, 'turtle', $baseUri);
        } catch (\Throwable $e) {
            Log::warning('[Solid] A response from the pod is not valid Turtle.', ['url' => $baseUri, 'error' => $e->getMessage()]);

            throw new PodException('The Solid server sent a response that is not valid Turtle.', 502);
        }

        return $graph;
    }

    private function assertSuccessful(Response $response, string $doing): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $reason = match (true) {
            $status === 401 => 'your Solid session has expired. Sign in to Solid again',
            $status === 403 => 'your WebID does not have permission here',
            $status === 404 => 'it does not exist',
            $status === 409 => 'it conflicts with something already there',
            $status === 413 => 'the Solid server refused it as too large',
            $status === 507 => 'your pod is full. Free space in your pod, then try again',
            default         => 'the Solid server answered HTTP ' . $status,
        };

        throw new PodException("Could not {$doing}: {$reason}.", /* A Solid 401 is not a Fleetbase 401: the console session is fine, the Solid one is not. */ match ($status) {
            401 => 409, 403, 404, 409 => $status, default => 502
        }, $status === 401 ? 'solid_unauthenticated' : null);
    }
}
