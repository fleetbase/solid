<?php

namespace Fleetbase\Solid\Tests\Unit;

use Fleetbase\Models\User;
use Fleetbase\Solid\Http\Controllers\DataController;
use Fleetbase\Solid\Services\PodService;
use Fleetbase\Solid\Services\ResourceSyncService;
use Fleetbase\Solid\Tests\Support\OidcTestCase;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

// As in SolidControllerServerConfigTest: this package's dev install has no laravel/framework, so
// core-api's base controller and user and the config(), auth(), session() and response() helpers get stand-ins,
// only where the real ones are missing.
foreach ([
    'Illuminate\Foundation\Auth\Access\AuthorizesRequests',
    'Illuminate\Foundation\Bus\DispatchesJobs',
    'Illuminate\Foundation\Validation\ValidatesRequests',
] as $trait) {
    if (!trait_exists($trait)) {
        $namespace = substr($trait, 0, strrpos($trait, '\\'));
        $name      = substr($trait, strrpos($trait, '\\') + 1);
        eval("namespace {$namespace}; trait {$name} {}");
    }
}
if (!class_exists('Illuminate\Foundation\Auth\User')) {
    eval('namespace Illuminate\Foundation\Auth; class User extends \Illuminate\Database\Eloquent\Model {}');
}
if (!function_exists('config')) {
    eval('function config($key = null, $default = null) { $config = \Illuminate\Container\Container::getInstance()->make("config"); return $key === null ? $config : $config->get($key, $default); }');
}
if (!function_exists('auth')) {
    eval('function auth() { return \Illuminate\Container\Container::getInstance()->make("auth"); }');
}
if (!function_exists('session')) {
    eval('function session($key = null, $default = null) { $session = \Illuminate\Container\Container::getInstance()->make("session"); return $key === null ? $session : $session->get($key, $default); }');
}
if (!function_exists('response')) {
    eval('function response() { return \Illuminate\Container\Container::getInstance()->make(\Illuminate\Contracts\Routing\ResponseFactory::class); }');
}

/**
 * The export dialog's record counts: only the kinds the signed-in user may export are counted.
 */
class DataControllerCountsTest extends OidcTestCase
{
    private ?User $user = null;

    protected function setUp(): void
    {
        parent::setUp();

        $container = Container::getInstance();
        $container->instance('config', new Repository(['api' => ['cache' => ['enabled' => false]]]));
        $session   = new Store('solid-test', new ArraySessionHandler(120));
        $session->put('company', 'company-1');
        $container->instance('session', $session);
        $container->instance('auth', new class($this) {
            public function __construct(private DataControllerCountsTest $test)
            {
            }

            public function user(): ?User
            {
                return $this->test->signedIn();
            }
        });
        $container->instance(ResponseFactory::class, new class {
            public function json($data = [], $status = 200): JsonResponse
            {
                return new JsonResponse($data, $status);
            }
        });
    }

    public function signedIn(): ?User
    {
        return $this->user;
    }

    public function testNobodySignedInIsCountedNothing(): void
    {
        $response = $this->controller(['contacts' => 3])->counts();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['counts' => [], 'allowed' => []], $response->getData(true));
    }

    public function testAnAdministratorIsCountedEveryKind(): void
    {
        $this->user = (new User())->forceFill(['type' => 'admin']);
        $counts     = array_fill_keys(array_keys(ResourceSyncService::RESOURCE_TYPES), 2);

        $data = $this->controller($counts)->counts()->getData(true);

        $this->assertSame(array_keys(ResourceSyncService::RESOURCE_TYPES), $data['allowed']);
        $this->assertSame($counts, $data['counts']);
    }

    public function testAUserWhosePermissionsCannotBeReadMayExportNothing(): void
    {
        // There is no permission store here, so every check fails, and a failed check is a refusal.
        $this->user = (new User())->forceFill(['type' => 'user']);

        $data = $this->controller(['contacts' => 3])->counts()->getData(true);

        $this->assertSame(['counts' => [], 'allowed' => []], $data);
    }

    public function testRecordsThatCannotBeCountedAnswerAServerError(): void
    {
        $response = $this->controller(null)->counts();

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['errors' => ['The number of records could not be counted. Fleet-Ops may not be installed.']], $response->getData(true));
    }

    /**
     * @param array<string, int>|null $counts what the organization has, or null when counting fails
     */
    private function controller(?array $counts): DataController
    {
        $sync = new class(new PodService(), $counts) extends ResourceSyncService {
            public ?string $company = null;

            /** @param array<string, int>|null $fixed */
            public function __construct(PodService $pods, private ?array $fixed)
            {
                parent::__construct($pods);
            }

            public function counts(string $companyUuid): array
            {
                $this->company = $companyUuid;
                if ($this->fixed === null) {
                    throw new \RuntimeException('Fleet-Ops is not installed.');
                }

                return $this->fixed;
            }
        };

        return new DataController(new PodService(), $sync);
    }
}
