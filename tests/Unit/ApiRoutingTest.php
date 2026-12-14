<?php

declare(strict_types=1);

use ApiEndpoints\ApiEndpointHandlers;
use ApiEndpoints\ApiEndpointRoutes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';
require_once __DIR__ . '/../fixtures/RecordingControllerHandlers.php';

/**
 * Records every handler call instead of running a controller.
 */
class RecordingEndpointHandlers
{
    /** @var list<array{0: string, 1: list<mixed>}> */
    public array $calls = [];

    public function __call(string $name, array $args): mixed
    {
        $this->calls[] = [$name, $args];
        return null;
    }
}

/**
 * Plugin with recorded ticket creation and injected endpoint handlers.
 */
class RoutingTestPlugin extends ApiEndpointsPlugin
{
    public RecordingEndpointHandlers $handlers;

    public function __construct()
    {
        $this->handlers = new RecordingEndpointHandlers();
    }

    protected function createEndpointHandlers(): object
    {
        return $this->handlers;
    }

    public function handleTicketCreation($format)
    {
        $this->handlers->calls[] = ['handleTicketCreation', [$format]];
        return null;
    }
}

/**
 * Every endpoint is a route of osTicket's api dispatcher (api/http.php).
 *
 * The dispatcher is a copy of osTicket 1.18.5's, so these tests cover the
 * core's matching rules: one HTTP method per route, positional arguments,
 * missing optional trailing groups.
 */
/**
 * A plugin whose route setup fails
 */
class FailingRoutesPlugin extends ApiEndpointsPlugin
{
    public function __construct()
    {
    }

    protected function createEndpointHandlers(): object
    {
        throw new RuntimeException('route setup failed');
    }
}

#[CoversClass(ApiEndpointsPlugin::class)]
#[CoversClass(ApiEndpointRoutes::class)]
#[CoversClass(ApiEndpointHandlers::class)]
class ApiRoutingTest extends TestCase
{
    /** @var list<string> */
    private array $coreCalls = [];

    private RoutingTestPlugin $plugin;

    protected function setUp(): void
    {
        Http::reset();
        Http::$throwOnResponse = true;
        $_POST = [];
        $this->coreCalls = [];
        ApiEndpointsPlugin::$cached_config = ['enabled' => true];
        $this->plugin = new RoutingTestPlugin();
    }

    protected function tearDown(): void
    {
        Http::reset();
        $_POST = [];
        unset($_SERVER['REQUEST_METHOD']);
        ApiEndpointsPlugin::$cached_config = null;
    }

    /**
     * The dispatcher api/http.php builds before it sends the api signal
     */
    private function coreDispatcher(): Dispatcher
    {
        return patterns(
            '',
            url_post('^/tickets\.(?P<format>xml|json|email)$', function ($format) {
                $this->coreCalls[] = 'create:' . $format;
            }),
            url('^/tasks/', patterns(
                '',
                url_post('^cron$', function () {
                    $this->coreCalls[] = 'tasks';
                })
            ))
        );
    }

    private function resolve(string $method, string $path): Dispatcher
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $dispatcher = $this->coreDispatcher();
        $this->plugin->onApiRequest($dispatcher);
        $dispatcher->resolve($path);

        return $dispatcher;
    }

    public static function routes(): array
    {
        return [
            'get ticket json' => ['GET', '/tickets/100010.json', 'getTicket', ['100010', 'json']],
            'get ticket xml' => ['GET', '/tickets/100010.xml', 'getTicket', ['100010', 'xml']],
            'update ticket patch' => ['PATCH', '/tickets/100010.json', 'updateTicket', ['100010', 'json']],
            'update ticket put' => ['PUT', '/tickets/100010.xml', 'updateTicket', ['100010', 'xml']],
            'delete ticket' => ['DELETE', '/tickets/100010.json', 'deleteTicket', ['100010', 'json']],
            'search without format' => ['GET', '/tickets/search', 'searchTickets', []],
            'search xml' => ['GET', '/tickets/search.xml', 'searchTickets', ['xml']],
            'stats' => ['GET', '/tickets/stats.json', 'getTicketStats', ['json']],
            'stats without format' => ['GET', '/tickets/stats', 'getTicketStats', []],
            'statuses' => ['GET', '/tickets/statuses.xml', 'getTicketStatuses', ['xml']],
            'attachment' => ['GET', '/tickets/attachments/42.json', 'downloadAttachment', ['42', 'json']],
            'subticket list' => ['GET', '/tickets/100010/subtickets.json', 'listSubtickets', ['100010', 'json']],
            'subticket link' => ['POST', '/tickets/100010/subtickets.json', 'linkSubticket', ['100010', 'json']],
            'parent get' => ['GET', '/tickets/100011/parent.xml', 'getParentTicket', ['100011', 'xml']],
            'parent unlink' => ['DELETE', '/tickets/100011/parent.json', 'unlinkParent', ['100011', 'json']],
            'ticket number with dash' => ['GET', '/tickets/ABC-123.json', 'getTicket', ['ABC-123', 'json']],
        ];
    }

    #[Test]
    #[DataProvider('routes')]
    public function routesEachEndpointToItsHandler(string $method, string $path, string $handler, array $args): void
    {
        $this->resolve($method, $path);

        $this->assertSame([[$handler, $args]], $this->plugin->handlers->calls);
        $this->assertSame([], $this->coreCalls);
    }

    public static function wrongMethods(): array
    {
        return [
            'post on ticket' => ['POST', '/tickets/100010.json', ['GET', 'PATCH', 'PUT', 'DELETE']],
            'delete on search' => ['DELETE', '/tickets/search.json', ['GET']],
            'post on stats' => ['POST', '/tickets/stats', ['GET']],
            'delete on attachment' => ['DELETE', '/tickets/attachments/42.json', ['GET']],
            'put on subtickets' => ['PUT', '/tickets/100010/subtickets.json', ['GET', 'POST']],
            'post on parent' => ['POST', '/tickets/100011/parent.json', ['GET', 'DELETE']],
        ];
    }

    #[Test]
    #[DataProvider('wrongMethods')]
    public function answersAKnownPathWithTheWrongMethodAsNotAllowed(string $method, string $path, array $allowed): void
    {
        $this->resolve($method, $path);

        $this->assertSame([['methodNotAllowed', [$allowed, $this->formatOf($path)]]], $this->plugin->handlers->calls);
    }

    /** The response format a 405 is answered in: the URL extension, JSON without one */
    private function formatOf(string $path): string
    {
        return preg_match('/\.(json|xml)$/', $path, $m) ? $m[1] : 'json';
    }

    /**
     * The api signal runs for every API request, osTicket's own endpoints
     * included; a failure of the plugin must not break them
     */
    #[Test]
    public function aFailingRouteSetupLeavesOsTicketsRoutesWorking(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $dispatcher = $this->coreDispatcher();
        $log = tempnam(sys_get_temp_dir(), 'log');
        $previousLog = (string)ini_get('error_log');
        ini_set('error_log', $log);
        try {
            (new FailingRoutesPlugin())->onApiRequest($dispatcher);
        } finally {
            ini_set('error_log', $previousLog);
        }

        $dispatcher->resolve('/tickets.json');

        $this->assertSame(['create:json'], $this->coreCalls);
        $this->assertStringContainsString('route setup failed', (string)file_get_contents($log));
        unlink($log);
    }

    #[Test]
    public function fixedPathWordsAreNotTakenAsTicketNumbers(): void
    {
        $this->resolve('DELETE', '/tickets/stats.json');

        $this->assertSame([['methodNotAllowed', [['GET'], 'json']]], $this->plugin->handlers->calls);
    }

    #[Test]
    public function acceptsMethodEmulationThroughPostField(): void
    {
        $_POST = ['_method' => 'PATCH', 'departmentId' => '2'];

        $this->resolve('POST', '/tickets/100010.json');

        $this->assertSame([['updateTicket', ['100010', 'json']]], $this->plugin->handlers->calls);
    }

    #[Test]
    public function ticketCreationStillGoesThroughThePluginBeforeCore(): void
    {
        $this->resolve('POST', '/tickets.json');

        $this->assertSame([['handleTicketCreation', ['json']]], $this->plugin->handlers->calls);
        $this->assertSame([], $this->coreCalls);
    }

    #[Test]
    public function leavesCoreRoutesInPlaceBehindThePluginRoutes(): void
    {
        $this->resolve('POST', '/tasks/cron');

        $this->assertSame(['tasks'], $this->coreCalls);
        $this->assertSame([], $this->plugin->handlers->calls);
    }

    #[Test]
    public function unknownPathsFallThroughToCore(): void
    {
        try {
            $this->resolve('GET', '/tickets/100010/notes.json');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }

        $this->assertSame(400, Http::$lastResponse['code'] ?? null);
        $this->assertSame([], $this->plugin->handlers->calls);
    }

    #[Test]
    public function everyRouteNamesAnExistingHandler(): void
    {
        $handlers = ['methodNotAllowed'];
        foreach (ApiEndpointRoutes::definitions() as [, $methods]) {
            array_push($handlers, ...array_values($methods));
        }

        foreach (array_unique($handlers) as $handler) {
            $this->assertTrue(
                method_exists(ApiEndpointHandlers::class, $handler),
                "ApiEndpointHandlers::$handler() does not exist"
            );
        }
    }

    #[Test]
    public function aRouteOfAnotherPluginForTheSameUrlAndAnotherMethodIsStillReached(): void
    {
        $other = [];
        $dispatcher = $this->coreDispatcher();
        $dispatcher->urls[] = url_post('^/tickets/(?P<number>[^/.]+)\.json$', function ($number) use (&$other) {
            $other[] = $number;
        });
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $this->plugin->onApiRequest($dispatcher);
        $dispatcher->resolve('/tickets/100010.json');

        $this->assertSame(['100010'], $other);
        $this->assertSame([], $this->plugin->handlers->calls);
    }

    #[Test]
    public function theMethodNotAllowedAnswersOfNumberUrlsComeLast(): void
    {
        $dispatcher = $this->coreDispatcher();

        $this->plugin->onApiRequest($dispatcher);

        $fallbacks = count(ApiEndpointRoutes::buildFallbacks($this->plugin->handlers));
        $this->assertGreaterThan(0, $fallbacks);
        foreach (array_slice($dispatcher->urls, -$fallbacks) as $route) {
            $this->assertFalse($route->method, 'a fallback answers every method');
        }
        $coreCreate = array_search(true, array_map(
            fn($r) => $r->method === 'POST' && str_contains($r->regex, 'xml|json|email') && !is_array($r->func),
            $dispatcher->urls
        ), true);
        $this->assertGreaterThan($fallbacks - 1, count($dispatcher->urls) - $fallbacks - 1);
        $this->assertNotFalse($coreCreate);
        $this->assertLessThan(count($dispatcher->urls) - $fallbacks, $coreCreate);
    }

    public static function controllerCalls(): array
    {
        return [
            'get ticket' => ['GET', '/tickets/100010.json', [], 'application/json', 'getTicket', ['100010']],
            'get ticket xml' => ['GET', '/tickets/100010.xml', [], 'application/xml', 'getTicket', ['100010']],
            'update patch' => ['PATCH', '/tickets/100010.json', ['priorityId' => '2'], 'text/plain', 'update', ['100010', ['priorityId' => '2']]],
            'update put' => ['PUT', '/tickets/100010.json', ['priorityId' => '2'], 'text/plain', 'update', ['100010', ['priorityId' => '2']]],
            'delete' => ['DELETE', '/tickets/100010.json', [], 'text/plain', 'deleteTicket', ['100010']],
            'stats' => ['GET', '/tickets/stats', [], 'application/json', 'getTicketStats', []],
            'statuses xml' => ['GET', '/tickets/statuses.xml', [], 'application/xml', 'getTicketStatuses', []],
            'attachment' => ['GET', '/tickets/attachments/42.json', [], 'application/json', 'downloadAttachment', [42]],
            'subtickets' => ['GET', '/tickets/100010/subtickets.json', [], 'application/json', 'getList', ['100010']],
            'link' => ['POST', '/tickets/100010/subtickets.json', ['childId' => '100011'], 'application/json', 'createLink', ['100010', '100011']],
            'parent' => ['GET', '/tickets/100011/parent.json', [], 'application/json', 'getParent', ['100011']],
            'unlink' => ['DELETE', '/tickets/100011/parent.json', [], 'application/json', 'unlinkChild', ['100011']],
        ];
    }

    #[Test]
    #[DataProvider('controllerCalls')]
    public function everyRouteReachesItsControllerMethodThroughTheRealHandler(
        string $method,
        string $path,
        array $body,
        string $contentType,
        string $controllerMethod,
        array $controllerArgs
    ): void {
        $this->dispatchThroughTheRealHandler($method, $path, $body, $contentType, $controllerMethod, $controllerArgs);
    }

    /**
     * The routes that answer with data and so in the format of the URL; the
     * others answer in plain text whatever the format
     */
    public static function routesAnsweringInTheRequestedFormat(): array
    {
        return array_filter(self::controllerCalls(), static fn(array $case) => $case[3] === 'application/json');
    }

    /**
     * The format of the URL reaches every handler that answers in it: a
     * handler that lost its $format argument would answer JSON for .xml
     */
    #[Test]
    #[DataProvider('routesAnsweringInTheRequestedFormat')]
    public function everyRouteThatAnswersInTheRequestedFormatAnswersInXml(
        string $method,
        string $path,
        array $body,
        string $contentType,
        string $controllerMethod,
        array $controllerArgs
    ): void {
        $xmlPath = str_replace('.json', '.xml', $path);
        if ($xmlPath === $path) {
            $xmlPath = $path . '.xml';
        }

        $this->dispatchThroughTheRealHandler($method, $xmlPath, $body, 'application/xml', $controllerMethod, $controllerArgs);
    }

    /**
     * A request goes from the dispatcher through the real handler to the controller
     */
    private function dispatchThroughTheRealHandler(
        string $method,
        string $path,
        array $body,
        string $contentType,
        string $controllerMethod,
        array $controllerArgs
    ): void {
        RecordingControllerHandlers::reset();
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = $body;
        $_GET = [];
        $handlers = new RecordingControllerHandlers();
        $dispatcher = new Dispatcher();
        foreach (array_merge(ApiEndpointRoutes::build($handlers), ApiEndpointRoutes::buildFallbacks($handlers)) as $route) {
            $dispatcher->urls[] = $route;
        }

        try {
            $dispatcher->resolve($path);
            $this->fail('no response was sent');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }

        $this->assertSame(200, Http::$lastResponse['code'], (string)Http::$lastResponse['content']);
        $this->assertSame($contentType, Http::$lastResponse['contentType']);
        $this->assertSame([[$controllerMethod, $controllerArgs]], RecordingControllerHandlers::$calls);
        RecordingControllerHandlers::reset();
        unset($_SERVER['CONTENT_TYPE']);
    }

    /**
     * Every route is in openapi.yaml, so the reference cannot drift from the
     * routes. PUT is documented with PATCH ("Also accepts PUT").
     */
    #[Test]
    public function everyRouteIsDocumentedInOpenapi(): void
    {
        $documented = [];
        $path = null;
        foreach (file(__DIR__ . '/../../openapi.yaml', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('#^  (/\S*):$#', $line, $m)) {
                $path = $m[1];
            } elseif ($path !== null && preg_match('/^    (get|post|put|patch|delete):$/', $line, $m)) {
                $documented[$path][] = strtoupper($m[1]);
            }
        }

        foreach (ApiEndpointRoutes::definitions() as [$pattern, $methods]) {
            $template = preg_replace(
                ['/\(\?:\\\.\(\?P<format>json\|xml\)\)\?/', '/\\\.\(\?P<format>json\|xml\)/', '/\(\?P<(\w+)>[^)]*\)/', '/^\^|\$$/'],
                ['.{format}', '.{format}', '{$1}', ''],
                $pattern
            );
            $this->assertArrayHasKey($template, $documented, "openapi.yaml lacks $template");
            foreach (array_keys($methods) as $method) {
                $method = $method === 'PUT' ? 'PATCH' : $method;
                $this->assertContains($method, $documented[$template], "openapi.yaml lacks $method $template");
            }
        }
    }

    #[Test]
    public function registersNoRoutesWhileTheEndpointsAreDisabled(): void
    {
        ApiEndpointsPlugin::$cached_config = ['enabled' => false];
        $dispatcher = $this->coreDispatcher();

        $this->plugin->onApiRequest($dispatcher);

        $this->assertCount(2, $dispatcher->urls);
    }
}
