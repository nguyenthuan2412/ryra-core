<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Http\RedirectResponse;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\Session\Middleware\StartSession;
use Ryra\Core\Session\SessionServiceProvider;

/**
 * Runs each test in its own App with a real Request, the real service provider
 * and a temporary sessions folder. The previous App is put back afterwards.
 */
trait InteractsWithSession
{
    private ?object $previousApp = null;

    private string $root;

    private string $files;

    private Request $request;

    /** @var list<string> */
    private array $logged = [];

    private function bootSession(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);

        $this->root = \sys_get_temp_dir() . '/ryra-session-' . \bin2hex(\random_bytes(6));
        $this->files = $this->root . '/sessions';
        \mkdir($this->root);

        $this->logged = [];
        $this->configure();
        $this->newRequest();
    }

    private function shutdownSession(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
        $this->removeFolder($this->root);
    }

    private function removeFolder(string $path): void
    {
        foreach (\array_diff(\scandir($path), ['.', '..']) as $name) {
            \is_dir("$path/$name") ? $this->removeFolder("$path/$name") : \unlink("$path/$name");
        }
        \rmdir($path);
    }

    /**
     * Start a new App. "domain" is set so that only the test about a null domain depends on it.
     *
     * @param array<string, mixed> $session
     * @param list<string> $without
     */
    private function configure(array $session = [], array $without = []): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, null);

        $session += [
            'driver' => 'file',
            'lifetime' => 120,
            'expire_on_close' => false,
            'files' => $this->files,
            'connection' => null,
            'table' => 'sessions',
            'lottery' => [0, 100],
            'cookie' => 'sid',
            'path' => '/',
            'domain' => 'app.test',
            'secure' => null,
            'http_only' => true,
            'same_site' => 'lax',
            'partitioned' => false,
        ];

        $config = new Repository();
        $config->set('app', ['url' => 'http://app.test']);
        $config->set('session', \array_diff_key($session, \array_flip($without)));

        $app = App::getInstance();
        $app->singleton('config', static fn () => $config);
        $app->singleton('log', fn () => new class ($this->logged) {
            public function __construct(private array &$logged)
            {
            }

            public function get(): static
            {
                return $this;
            }

            public function __call(string $level, array $arguments): void
            {
                $this->logged[] = $level . ': ' . $arguments[0];
            }
        });
        $app->transient('request', fn () => $this->request);
        (new SessionServiceProvider($app))->register();
    }

    /**
     * Each request gets its own scoped services, like a coroutine of the server does.
     *
     * @param array<string, mixed> $cookies
     * @param array<string, string> $headers
     */
    private function newRequest(array $cookies = [], string $uri = '/', string $method = 'GET', array $headers = []): Request
    {
        $swoole = new \Swoole\Http\Request();
        $swoole->fd = 1;
        $swoole->cookie = $cookies;
        $swoole->header = $headers;
        $swoole->server = ['request_method' => $method, 'request_uri' => $uri, 'remote_addr' => '203.0.113.7'];

        $request = new Request();
        $request->initRequest($swoole);

        (new \ReflectionProperty(App::class, 'scopedInstances'))->setValue(App::getInstance(), []);

        return $this->request = $request;
    }

    /**
     * Send a request through StartSession.
     */
    private function visit(Request $request, ?callable $action = null): Response
    {
        return (new StartSession())->handle(
            $request,
            static fn (Request $request) => ($action ? $action($request->session()) : null) ?? new Response('ok'),
        );
    }

    private function targetUrl(Response $response): string
    {
        if ($response instanceof RedirectResponse) {
            return $response->getTargetUrl();
        }

        $this->fail('Expected a redirect, got ' . $response::class . '.');
    }

    private function sessionId(Response $response): string
    {
        $cookies = $response->headers->getCookies();
        $this->assertCount(1, $cookies);

        return $cookies[0]->getValue();
    }

    /**
     * Run with the error handler App installs: every PHP notice, warning and deprecation is an exception.
     */
    private function withFrameworkErrorHandler(callable $callback): mixed
    {
        \set_error_handler(static function (int $level, string $message, ?string $file = null, ?int $line = null): never {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });

        try {
            return $callback();
        } finally {
            \restore_error_handler();
        }
    }
}
