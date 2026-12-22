<?php

namespace Fleetbase\Solid\Tests\Unit;

use Fleetbase\Expansions\Request as RequestExpansion;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Models\Setting;
use Fleetbase\Solid\Http\Controllers\SolidController;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

// This package's dev install has the illuminate/* components core-api needs, but not
// laravel/framework, so core-api's base controller and form requests would not load.
// These stand-ins only apply when the real classes are missing.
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
if (!class_exists('Illuminate\Foundation\Http\FormRequest')) {
    eval('namespace Illuminate\Foundation\Http; class FormRequest extends \Illuminate\Http\Request {}');
}
if (!function_exists('config')) {
    eval('function config($key = null, $default = null) { $config = \Illuminate\Container\Container::getInstance()->make("config"); return $key === null ? $config : $config->get($key, $default); }');
}
if (!function_exists('response')) {
    eval('function response() { return \Illuminate\Container\Container::getInstance()->make(\Illuminate\Contracts\Routing\ResponseFactory::class); }');
}

/**
 * Saving the Solid server settings from the admin console.
 *
 * The request's `server` input is read with core-api's `inputArray()` macro, because
 * Laravel 11+ ships a native `Request::array()` that would shadow a macro of that name.
 * The saved value is the defaults with the request's values on top.
 */
class SolidControllerServerConfigTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container();
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $container->instance('config', new Repository([
            'solid' => ['server' => ['host' => 'http://solid', 'port' => 3000, 'secure' => false]],
        ]));
        $container->instance(ResponseFactory::class, new class {
            public function json($data = [], $status = 200, array $headers = [], $options = 0): JsonResponse
            {
                return new JsonResponse($data, $status, $headers, $options);
            }
        });

        // Settings write to the `mysql` connection by default; here that is in-memory SQLite.
        $this->capsule = new Capsule($container);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'mysql');
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
        $container->instance('db', $this->capsule->getDatabaseManager());
        $this->capsule->schema('mysql')->create('settings', function ($table) {
            $table->increments('id');
            $table->string('key')->unique();
            $table->text('value')->nullable();
        });
        $this->capsule->schema('mysql')->create('solid_identities', function ($table) {
            $table->increments('id');
            $table->string('uuid')->nullable();
            $table->text('token_response')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        // core-api advances a settings cache version on every settings write.
        $container->instance('cache', new CacheRepository(new ArrayStore()));

        Request::macro('inputArray', (new RequestExpansion())->inputArray());
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Request::flushMacros();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    public function testSavingTheServerConfigMergesTheRequestOverTheDefaultsAndStoresIt(): void
    {
        $response = $this->controller()->saveServerConfig($this->request(['server' => ['host' => 'pods.example', 'port' => '443', 'secure' => true]]));

        $expected = ['host' => 'pods.example', 'port' => 443, 'secure' => true, 'issuer' => null];
        $this->assertSame($expected, $response->getData(true));
        // Setting's value is cast from JSON, so the stored row reads back as the array.
        $this->assertSame($expected, Setting::where('key', 'system.solid.server')->value('value'));
    }

    public function testChangingTheServerSignsEveryoneOutOfSolid(): void
    {
        $this->capsule->getConnection('mysql')->table('solid_identities')->insert(['uuid' => 'a', 'token_response' => '{"access_token":"old"}']);

        $this->controller()->saveServerConfig($this->request(['server' => ['host' => 'pods.example', 'port' => 443, 'secure' => true]]));
        $this->assertSame(0, $this->capsule->getConnection('mysql')->table('solid_identities')->whereNotNull('token_response')->count(), 'Tokens from the old server are dropped.');

        $this->capsule->getConnection('mysql')->table('solid_identities')->update(['token_response' => '{"access_token":"new"}']);
        $this->controller()->saveServerConfig($this->request(['server' => ['host' => 'pods.example', 'port' => 443, 'secure' => true]]));
        $this->assertSame(1, $this->capsule->getConnection('mysql')->table('solid_identities')->whereNotNull('token_response')->count(), 'Saving the same server keeps everyone signed in.');
    }

    public function testARequestWithoutServerSettingsStoresTheDefaults(): void
    {
        $response = $this->controller()->saveServerConfig($this->request([]));

        // The default host carries a scheme; it is split into host and secure.
        $this->assertSame(['host' => 'solid', 'port' => 3000, 'secure' => false, 'issuer' => null], $response->getData(true));
        $this->assertSame(1, Setting::where('key', 'system.solid.server')->count());
    }

    public function testAHostTypedAsAUrlIsSplitIntoItsParts(): void
    {
        $response = $this->controller()->saveServerConfig($this->request(['server' => ['host' => 'https://solid.example:8443/', 'port' => 3000, 'secure' => false]]));

        $this->assertSame(['host' => 'solid.example', 'port' => 8443, 'secure' => true, 'issuer' => null], $response->getData(true));
    }

    public function testAnHttpsUrlWithoutAPortUses443(): void
    {
        $config = SolidController::normalizeServerConfig(['host' => 'https://solidcommunity.net', 'port' => null, 'secure' => false]);

        $this->assertSame(['host' => 'solidcommunity.net', 'port' => 443, 'secure' => true, 'issuer' => null], $config);
    }

    public function testTheIssuerIsSavedAndAnEmptyIssuerIsNull(): void
    {
        $saved = $this->controller()->saveServerConfig($this->request(['server' => ['host' => 'solid.example', 'port' => 443, 'secure' => true, 'issuer' => ' https://id.example/ ']]));
        $this->assertSame('https://id.example/', $saved->getData(true)['issuer']);

        $cleared = $this->controller()->saveServerConfig($this->request(['server' => ['host' => 'solid.example', 'port' => 443, 'secure' => true, 'issuer' => '']]));
        $this->assertNull($cleared->getData(true)['issuer']);
    }

    public function testInvalidSettingsAreRefusedWithMessagesAndNotStored(): void
    {
        $response = $this->controller()->saveServerConfig($this->request(['server' => ['host' => '', 'port' => 70000, 'issuer' => 'not a url']]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertCount(3, $response->getData(true)['errors']);
        $this->assertSame(0, Setting::where('key', 'system.solid.server')->count());
    }

    public function testUnknownKeysAreNotStored(): void
    {
        $response = $this->controller()->saveServerConfig($this->request(['server' => ['host' => 'solid.example', 'port' => 443, 'secure' => true, 'evil' => 'x']]));

        $this->assertArrayNotHasKey('evil', $response->getData(true));
    }

    private function controller(): SolidController
    {
        // The pod service isn't used to save settings, and building it needs a Solid server.
        return (new \ReflectionClass(SolidController::class))->newInstanceWithoutConstructor();
    }

    private function request(array $input): AdminRequest
    {
        return AdminRequest::create('/solid/int/v1/server-config', 'POST', $input);
    }
}
