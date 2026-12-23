<?php

namespace Fleetbase\Solid\Http\Controllers;

use Fleetbase\Http\Controllers\Controller as BaseController;
use Fleetbase\Solid\Exceptions\PodException;
use Fleetbase\Solid\Models\SolidIdentity;
use Fleetbase\Solid\Services\PodService;
use Fleetbase\Solid\Services\ResourceSyncService;
use Fleetbase\Support\Auth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The console's pod browser.
 *
 * Every location is a `path` relative to the pod root (`''` is the root, `vehicles/` a folder,
 * `vehicles/V-1.ttl` a file), sent as a query or body parameter so nested folders work. The old
 * `{slug}` route segments could not carry a `/`, so nothing below the top level could be opened.
 */
class DataController extends BaseController
{
    public function __construct(protected PodService $pods, protected ResourceSyncService $sync)
    {
    }

    /**
     * A folder's contents. `path` defaults to the pod root.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->withPod($request, function (SolidIdentity $identity, string $podUrl) use ($request) {
            $folderUrl = $this->pods->resolveUrl($podUrl, $this->path($request), true);
            $path      = $this->pods->relativePath($podUrl, $folderUrl);

            return [
                'pod_url'     => $podUrl,
                'folder_url'  => $folderUrl,
                'path'        => $path,
                'breadcrumbs' => $this->breadcrumbs($path),
                'contents'    => $this->pods->listContainer($identity, $podUrl, $folderUrl),
            ];
        });
    }

    /**
     * One file, with a text preview when it is small enough.
     */
    public function showFile(Request $request): JsonResponse
    {
        return $this->withPod($request, function (SolidIdentity $identity, string $podUrl) use ($request) {
            $path = $this->path($request);
            if ($path === '' || str_ends_with($path, '/')) {
                throw new PodException('Choose a file, not a folder.', 422);
            }

            $file                = $this->pods->readFile($identity, $podUrl, $this->pods->resolveUrl($podUrl, $path));
            $folder              = dirname((string) $file['path']);
            $file['breadcrumbs'] = $this->breadcrumbs($folder === '.' ? '' : $folder . '/');

            return $file;
        });
    }

    /**
     * Create a folder `name` inside the folder at `path`.
     */
    public function createFolder(Request $request): JsonResponse
    {
        return $this->withPod($request, function (SolidIdentity $identity, string $podUrl) use ($request) {
            $request->validate([
                // A folder name is one path segment: no slashes, and not "." or "..".
                'name' => ['required', 'string', 'max:120', 'not_regex:#[/\\\\]#', 'not_in:.,..'],
                'path' => ['nullable', 'string'],
            ], [
                'name.required'  => 'Enter a name for the folder.',
                'name.not_regex' => 'A folder name cannot contain "/" or "\\".',
                'name.not_in'    => 'Choose a folder name other than "." or "..".',
                'name.max'       => 'Keep the folder name under 120 characters.',
            ]);

            $parentUrl = $this->pods->resolveUrl($podUrl, $this->path($request), true);
            $folderUrl = $this->pods->createFolder($identity, $parentUrl, trim($request->string('name')->toString()));

            return [
                'folder_url' => $folderUrl,
                'path'       => $this->pods->relativePath($podUrl, $folderUrl),
            ];
        });
    }

    /**
     * Delete files and folders. A folder goes with everything inside it.
     */
    public function delete(Request $request): JsonResponse
    {
        return $this->withPod($request, function (SolidIdentity $identity, string $podUrl) use ($request) {
            $request->validate([
                'paths'   => ['required', 'array', 'min:1', 'max:200'],
                'paths.*' => ['required', 'string'],
            ], ['paths.required' => 'Choose at least one file or folder to delete.']);

            $deleted = 0;
            foreach ((array) $request->input('paths') as $path) {
                $deleted += $this->pods->delete($identity, $podUrl, $this->pods->resolveUrl($podUrl, is_string($path) ? $path : ''));
            }

            return ['deleted' => $deleted];
        });
    }

    /**
     * How many records of each kind the current organization has, for the export dialog.
     */
    public function counts(): JsonResponse
    {
        $allowed = $this->exportableTypes();

        try {
            $counts = $this->sync->counts((string) session('company'));
        } catch (\Throwable $e) {
            Log::error('[Solid] Counting records for export failed.', ['error' => $e->getMessage()]);

            return response()->json(['errors' => ['The number of records could not be counted. Fleet-Ops may not be installed.']], 500);
        }

        // Only what this user may export is counted for them.
        return response()->json(['counts' => array_intersect_key($counts, array_flip($allowed)), 'allowed' => $allowed]);
    }

    /**
     * Export Fleet-Ops records to the pod as Turtle.
     */
    public function importResources(Request $request): JsonResponse
    {
        return $this->withPod($request, function (SolidIdentity $identity, string $podUrl) use ($request) {
            $request->validate([
                'resource_types'   => ['required', 'array', 'min:1'],
                'resource_types.*' => ['in:' . implode(',', array_keys(ResourceSyncService::RESOURCE_TYPES))],
                'path'             => ['nullable', 'string'],
            ], ['resource_types.required' => 'Choose at least one kind of record to export.']);

            $types   = array_values(array_unique(array_filter((array) $request->input('resource_types'), 'is_string')));
            $refused = array_diff($types, $this->exportableTypes());
            if ($refused !== []) {
                throw new PodException('You do not have permission to export ' . implode(', ', $refused) . '. An administrator can give you the Solid export permission and the Fleet-Ops permission to list them.', 403);
            }

            $targetUrl = $this->pods->resolveUrl($podUrl, $this->path($request), true);

            if (!$this->pods->canWrite($identity, $targetUrl)) {
                throw new PodException('Your WebID cannot write to ' . ($this->pods->relativePath($podUrl, $targetUrl) ?: 'the pod root') . '. Choose a folder you can write to, or give your WebID write access in the pod.', 403);
            }

            $result = $this->sync->importResources($identity, $targetUrl, $types, (string) session('company'));

            return [
                'target_url' => $targetUrl,
                'path'       => $this->pods->relativePath($podUrl, $targetUrl),
                ...$result,
            ];
        });
    }

    /**
     * Run $callback for the signed-in Solid identity and answer with its result as JSON.
     *
     * Validation errors answer 422 with their messages; PodException with its own status and
     * message. Anything else is logged and answered with a generic 502, so a server error does
     * not leak a stack trace or internal URL to the console.
     */
    private function withPod(Request $request, \Closure $callback): JsonResponse
    {
        try {
            $identity = SolidIdentity::current();
            if (!$identity->getAccessToken()) {
                throw new PodException('Sign in to Solid first.', 409, 'solid_unauthenticated');
            }

            return response()->json($callback($identity, $this->pods->getProfileData($identity)['pod_url']));
        } catch (ValidationException $e) {
            return response()->json(['errors' => collect($e->errors())->flatten()->values()], 422);
        } catch (PodException $e) {
            return response()->json(['errors' => [$e->getMessage()], 'reason' => $e->reason], $e->status());
        } catch (\Throwable $e) {
            Log::error('[Solid] A pod request failed.', ['route' => $request->path(), 'error' => $e->getMessage()]);

            return response()->json(['errors' => ['The Solid server could not be reached. Check the Solid server settings and try again.']], 502);
        }
    }

    /**
     * The record types the signed-in user may export (see ResourceSyncService::permittedTypes).
     *
     * @return list<string>
     */
    private function exportableTypes(): array
    {
        $user = Auth::getUserFromSession();
        if (!$user) {
            return [];
        }

        return ResourceSyncService::permittedTypes(static function (string $permission): bool {
            try {
                return Auth::can($permission);
            } catch (\Throwable) {
                return false;
            }
        }, (bool) $user->isAdmin());
    }

    private function path(Request $request): string
    {
        $path = $request->input('path');

        return is_string($path) ? $path : '';
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    private function breadcrumbs(string $path): array
    {
        $crumbs  = [];
        $current = '';
        foreach (array_filter(explode('/', $path), static fn ($segment) => $segment !== '') as $segment) {
            $current .= $segment . '/';
            $crumbs[] = ['name' => $segment, 'path' => $current];
        }

        return $crumbs;
    }
}
