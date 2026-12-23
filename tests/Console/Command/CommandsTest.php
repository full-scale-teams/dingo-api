<?php

namespace Dingo\Api\Tests\Console\Command;

use Dingo\Api\Console\Command\Cache;
use Dingo\Api\Console\Command\Routes;
use Dingo\Api\Provider\LaravelServiceProvider;
use Dingo\Api\Tests\Stubs\ConsoleRouteServiceProviderStub;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\RouteListCommand;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Runs the console commands in a real application. Each test gets its own process because
 * booting an application replaces the error handlers and the facade / container instances.
 *
 * @runTestsInSeparateProcesses
 */
#[RunTestsInSeparateProcesses]
class CommandsTest extends TestCase
{
    private $basePath;

    private $errorHandler;

    private $exceptionHandler;

    protected function setUp(): void
    {
        $this->errorHandler = set_error_handler(null);
        restore_error_handler();
        $this->exceptionHandler = set_exception_handler(null);
        restore_exception_handler();

        $this->basePath = sys_get_temp_dir().'/dingo-api-'.bin2hex(random_bytes(8));

        foreach (['app', 'bootstrap/cache', 'config', 'storage/framework/views', 'storage/logs'] as $directory) {
            mkdir($this->basePath.'/'.$directory, 0777, true);
        }

        $this->write('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');

        $this->write('config/app.php', '<?php return '.var_export([
            'name' => 'Dingo',
            'env' => 'testing',
            'debug' => true,
            'key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'cipher' => 'AES-256-CBC',
            'providers' => \Illuminate\Support\ServiceProvider::defaultProviders()->merge([
                LaravelServiceProvider::class,
                ConsoleRouteServiceProviderStub::class,
            ])->toArray(),
        ], true).';');

        $this->write('config/api.php', '<?php return '.var_export(['prefix' => 'api', 'debug' => true], true).';');

        $this->write('bootstrap/app.php', <<<'PHP'
<?php

$app = new Illuminate\Foundation\Application(dirname(__DIR__));
$app->singleton(Illuminate\Contracts\Http\Kernel::class, Illuminate\Foundation\Http\Kernel::class);
$app->singleton(Illuminate\Contracts\Console\Kernel::class, Illuminate\Foundation\Console\Kernel::class);
$app->singleton(Illuminate\Contracts\Debug\ExceptionHandler::class, Illuminate\Foundation\Exceptions\Handler::class);

return $app;
PHP
        );
    }

    protected function tearDown(): void
    {
        // Every application that was bootstrapped has put its own handlers on the stack.
        while (set_error_handler(null) !== $this->errorHandler) {
            restore_error_handler();
            restore_error_handler();
        }
        restore_error_handler();

        while (set_exception_handler(null) !== $this->exceptionHandler) {
            restore_exception_handler();
            restore_exception_handler();
        }
        restore_exception_handler();

        (new Filesystem)->deleteDirectory($this->basePath);
    }

    public function testCommandsAreRegisteredUnderTheirOwnNames()
    {
        $commands = $this->artisan()->all();

        $this->assertArrayHasKey('api:routes', $commands);
        $this->assertInstanceOf(Routes::class, $commands['api:routes']);
        $this->assertSame('List all registered API routes', $commands['api:routes']->getDescription());

        $this->assertArrayHasKey('api:cache', $commands);
        $this->assertInstanceOf(Cache::class, $commands['api:cache']);

        // The Laravel command must not be replaced by the API one.
        $this->assertSame(RouteListCommand::class, get_class($commands['route:list']));
    }

    public function testApiRoutesKeepsItsOptions()
    {
        $commands = $this->artisan()->all();
        $this->assertArrayHasKey('api:routes', $commands);

        $options = [];

        foreach ($commands['api:routes']->getNativeDefinition()->getOptions() as $option) {
            $type = $option->isArray() ? 'array' : ($option->isValueOptional() ? 'optional' : ($option->acceptValue() ? 'required' : 'flag'));
            $options[$option->getName()] = [$option->getShortcut(), $type, $option->getDefault()];
        }

        $this->assertSame([
            'json' => [null, 'flag', false],
            'method' => [null, 'optional', null],
            'action' => [null, 'optional', null],
            'name' => [null, 'optional', null],
            'domain' => [null, 'optional', null],
            'middleware' => [null, 'optional', null],
            'path' => [null, 'optional', null],
            'except-path' => [null, 'optional', null],
            'reverse' => ['r', 'flag', false],
            'except-vendor' => [null, 'flag', false],
            'only-vendor' => [null, 'flag', false],
            'sort' => [null, 'optional', null],
            'versions' => [null, 'array', []],
            'scopes' => ['S', 'array', []],
            'protected' => [null, 'flag', false],
            'unprotected' => [null, 'flag', false],
            'short' => [null, 'flag', false],
        ], $options);

        $this->assertSame([], $commands['api:routes']->getNativeDefinition()->getArguments());
    }

    public function testApiRoutesListsAndFiltersTheApiRoutes()
    {
        $all = ['users.index', 'closure.show', 'things.store'];

        foreach ([
            [[], $all],
            [['--reverse' => true], array_reverse($all)],
            [['-r' => true], array_reverse($all)],
            [['--sort' => 'name'], ['closure.show', 'things.store', 'users.index']],
            [['--versions' => ['v2']], ['things.store']],
            [['--scopes' => ['read_things']], ['things.store']],
            [['-S' => ['read_things']], ['things.store']],
            [['--protected' => true], ['things.store']],
            [['--unprotected' => true], ['users.index', 'closure.show']],
            [['--name' => 'users'], ['users.index']],
            [['--path' => 'closure'], ['closure.show']],
        ] as [$options, $expected]) {
            $names = array_column($this->routes('api:routes', $options), 'name');

            $this->assertSame($expected, $names, json_encode($options));
        }

        $this->assertSame(0, $this->artisan()->call('api:routes'));
    }

    public function testRouteListListsTheLaravelRoutes()
    {
        $names = array_column($this->routes('route:list'), 'name');

        $this->assertContains('web.page', $names);
        $this->assertNotContains('users.index', $names);

        $this->assertSame(0, $this->artisan()->call('route:list'));
    }

    public function testApiCacheWritesRoutesThatServeRequests()
    {
        // The second run starts from an application that already has cached routes.
        foreach ([1, 2] as $run) {
            $this->assertSame(0, $this->artisan()->call('api:cache'));

            $app = $this->application();
            $response = $this->get($app, '/api/closure/12');
            $this->assertTrue($app->routesAreCached());
            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            $this->assertSame('{"id":"12"}', $response->getContent());
            $this->assertInstanceOf(\Dingo\Api\Http\Response::class, $response);

            $this->assertSame('web page', $this->get($this->application(), '/web/page')->getContent());
            $this->assertSame(404, $this->get($this->application(), '/api/missing')->getStatusCode());

            $this->assertSame(
                ['users.index', 'closure.show', 'things.store'],
                array_column($this->routes('api:routes'), 'name')
            );
            $this->assertContains('web.page', array_column($this->routes('route:list'), 'name'));
        }
    }

    private function write($file, $contents)
    {
        file_put_contents($this->basePath.'/'.$file, $contents);
    }

    private function application()
    {
        return require $this->basePath.'/bootstrap/app.php';
    }

    private function artisan()
    {
        $kernel = $this->application()->make(ConsoleKernel::class);
        $kernel->bootstrap();

        return $kernel;
    }

    private function routes($command, array $options = [])
    {
        $kernel = $this->artisan();

        $status = $kernel->call($command, $options + ['--json' => true]);
        $output = $kernel->output();

        $this->assertSame(0, $status, $output);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    private function get($app, $uri)
    {
        return $app->make(HttpKernel::class)->handle(Request::create($uri));
    }
}
