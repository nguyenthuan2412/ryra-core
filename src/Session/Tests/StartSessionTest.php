<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Contracts\UserProvider;
use Ryra\Core\Auth\Drivers\SessionDriver;
use Ryra\Core\Http\Exception\Handler;
use Ryra\Core\Http\Middleware\HandleException;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\Session\Session;
use Ryra\Core\ValidatedDTO\ValidatedDTO;
use Ryra\Core\ValidatedDTO\ValidationException;

final class StartSessionTest extends TestCase
{
    use InteractsWithSession;

    protected function setUp(): void
    {
        $this->bootSession();
    }

    protected function tearDown(): void
    {
        $this->shutdownSession();
    }

    /**
     * The value of $key in a following request.
     */
    private function stored(string $id, string $key): mixed
    {
        $value = null;
        $this->visit($this->newRequest(['sid' => $id]), static function (Session $session) use ($key, &$value): void {
            $value = $session->get($key);
        });

        return $value;
    }

    public function test_data_is_kept_between_requests_with_the_same_cookie(): void
    {
        $request = $this->newRequest();
        $id = $this->sessionId($this->visit($request, static fn (Session $session) => $session->put('a', 1)));

        $this->assertTrue($request->hasSession());
        $this->assertSame(App::service('session'), $request->session());
        $this->assertSame(1, $this->stored($id, 'a'));
        $this->assertNull($this->stored(\str_repeat('b', 40), 'a'));
        $this->assertSame($id, $this->sessionId($this->visit($this->newRequest(['sid' => $id]))));
        $this->assertSame([], $this->logged);
    }

    public function test_cookie_attributes(): void
    {
        $before = \time();
        $cookie = $this->visit($this->newRequest())->headers->getCookies()[0];

        $this->assertSame('sid', $cookie->getName());
        $this->assertEqualsWithDelta($before + 7200, $cookie->getExpiresTime(), 2);
        $this->assertSame('/', $cookie->getPath());
        $this->assertSame('app.test', $cookie->getDomain());
        $this->assertFalse($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertFalse($cookie->isRaw());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertFalse($cookie->isPartitioned());

        $this->configure([
            'expire_on_close' => true, 'path' => '/admin', 'secure' => true,
            'http_only' => false, 'same_site' => 'none', 'partitioned' => true,
        ]);
        $cookie = $this->visit($this->newRequest())->headers->getCookies()[0];

        $this->assertSame(0, $cookie->getExpiresTime());
        $this->assertSame('/admin', $cookie->getPath());
        $this->assertTrue($cookie->isSecure());
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('none', $cookie->getSameSite());
        $this->assertTrue($cookie->isPartitioned());
    }

    public function test_cookie_defaults_when_optional_settings_are_missing(): void
    {
        $this->configure(without: ['http_only', 'same_site', 'partitioned']);
        $cookie = $this->visit($this->newRequest())->headers->getCookies()[0];

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertNull($cookie->getSameSite());
        $this->assertFalse($cookie->isPartitioned());
    }

    public function test_redirect_back_with_errors_input_and_flash(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(uri: '/form')));

        $response = $this->visit(
            $this->newRequest(['sid' => $id], '/save', 'POST'),
            static fn () => Response::redirect()->back()
                ->withErrors(['email' => ['Sai']])
                ->withInput(['email' => 'x'])
                ->with('status', 'failed'),
        );
        $this->assertSame('http://app.test/form', $this->targetUrl($response));

        $this->visit($this->newRequest(['sid' => $id], '/form'), function (Session $session): void {
            $this->assertSame(['email' => ['Sai']], $session->getErrors());
            $this->assertSame('x', $session->getOldInput('email'));
            $this->assertSame('failed', $session->get('status'));
        });
    }

    public function test_the_lottery_decides_when_old_sessions_are_deleted(): void
    {
        \mkdir($this->files);
        $old = "{$this->files}/old";

        \touch($old, \time() - 7300);
        $this->visit($this->newRequest());
        $this->assertFileExists($old);

        $this->configure(['lottery' => [100, 100]]);
        \touch("{$this->files}/recent", \time() - 7000);
        $this->visit($this->newRequest());
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists("{$this->files}/recent");
        $this->assertSame([], $this->logged);
    }

    public function test_a_session_that_cannot_be_saved_is_logged_and_the_response_is_still_sent(): void
    {
        $response = $this->visit(
            $this->newRequest(),
            static fn (Session $session) => $session->put('closure', static fn () => 1),
        );

        $this->assertSame('ok', $response->getContent());
        $this->assertSame(["error: Session could not be saved: Serialization of 'Closure' is not allowed"], $this->logged);
    }

    public function test_an_unreadable_session_file_is_kept_with_the_framework_error_handler(): void
    {
        $id = \str_repeat('a', 40);
        \mkdir($this->files);
        \file_put_contents("{$this->files}/$id", 'garbage');

        $this->withFrameworkErrorHandler(fn () => $this->visit(
            $this->newRequest(['sid' => $id]),
            static fn (Session $session) => $session->put('a', 1),
        ));

        $this->assertStringEqualsFile("{$this->files}/$id", 'garbage');
        $this->assertSame([], $this->logged);
    }

    /**
     * "domain" is null by default, and App turns the PHP 8.5 deprecation into an exception.
     */
    public function test_the_default_cookie_domain(): void
    {
        $this->configure(['domain' => null]);

        $response = $this->withFrameworkErrorHandler(fn () => $this->visit($this->newRequest()));

        $this->assertNull($response->headers->getCookies()[0]->getDomain());
    }

    public function test_the_cookie_cannot_write_outside_the_sessions_folder(): void
    {
        $this->visit($this->newRequest(['sid' => '../shell.php']), static fn (Session $session) => $session->put('a', '<?php'));

        $this->assertFileDoesNotExist($this->root . '/shell.php');
    }

    public function test_the_cookie_cannot_load_another_file_as_a_session(): void
    {
        \mkdir($this->files);
        \file_put_contents($this->root . '/avatar.jpg', \serialize(['login' => 1]));

        $this->assertNull($this->stored('../avatar.jpg', 'login'));
    }

    #[DataProvider('invalidCookies')]
    public function test_an_invalid_cookie_starts_a_new_session(string|array $cookie): void
    {
        \mkdir($this->files);
        $response = $this->withFrameworkErrorHandler(fn () => $this->visit($this->newRequest(['sid' => $cookie])));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $this->sessionId($response));
        $this->assertSame([], $this->logged);
    }

    public static function invalidCookies(): array
    {
        return [
            'empty' => [''],
            'current folder' => ['.'],
            'sub folder' => ['a/b'],
            'nul byte' => ["a\0b"],
            'too long' => [\str_repeat('a', 400)],
            'array (sid[]=x)' => [['x']],
        ];
    }

    public function test_login_changes_the_session_id(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest()));

        $response = $this->visit(
            $this->newRequest(['sid' => $id]),
            fn () => $this->guard()->login($this->user()),
        );
        $new = $this->sessionId($response);

        $this->assertNotSame($id, $new, 'an id known before login must not be logged in');
        $this->visit($this->newRequest(['sid' => $id]), fn () => $this->assertNull($this->guard()->user()));
        $this->visit($this->newRequest(['sid' => $new]), fn () => $this->assertNotNull($this->guard()->user()));
    }

    public function test_an_active_session_is_not_deleted_when_its_data_does_not_change(): void
    {
        $request = fn (string $id) => $this->newRequest(['sid' => $id], '/same');
        $id = $this->sessionId($this->visit($this->newRequest(uri: '/same')));
        for ($i = 0; $i < 12; $i++) {
            $this->visit($request($id));
        }

        \touch("{$this->files}/$id", \time() - 7000);
        $this->visit($request($id));
        \clearstatcache();

        $this->assertEqualsWithDelta(\time(), \filemtime("{$this->files}/$id"), 5);
    }

    public function test_redirect_back_goes_to_the_last_page_not_to_a_post(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(uri: '/form')));
        $submit = fn () => $this->targetUrl($this->visit(
            $this->newRequest(['sid' => $id], '/save', 'POST'),
            static fn () => Response::redirect()->back(),
        ));

        $this->assertSame('http://app.test/form', $submit());
        $this->assertSame('http://app.test/form', $submit(), 'second failed submit');
    }

    public function test_redirect_back_ignores_ajax_requests(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(uri: '/form')));
        $this->visit($this->newRequest(['sid' => $id], '/poll', headers: ['x-requested-with' => 'XMLHttpRequest']));

        $target = $this->targetUrl($this->visit(
            $this->newRequest(['sid' => $id], '/save', 'POST'),
            static fn () => Response::redirect()->back(),
        ));

        $this->assertSame('http://app.test/form', $target);
    }

    /**
     * The example in the Session and Response guides: failedValidation() redirects back with the errors.
     * HandleException is global, so it runs outside StartSession.
     */
    public function test_errors_set_by_failed_validation_reach_the_next_request(): void
    {
        $app = App::getInstance();
        $app->singleton('http.handle_exception', static fn () => new Handler($app));
        $id = $this->sessionId($this->visit($this->newRequest(uri: '/form')));

        $response = (new HandleException($app))->handle(
            $this->newRequest(['sid' => $id], '/save', 'POST'),
            fn (Request $request) => $this->visit(
                $request,
                static fn () => throw new ValidationException('Invalid', RedirectingDTO::class, ['email' => ['Sai']]),
            ),
        );
        $this->assertSame('http://app.test/form', $this->targetUrl($response));

        $this->visit(
            $this->newRequest(['sid' => $id], '/form'),
            fn (Session $session) => $this->assertSame(['email' => ['Sai']], $session->getErrors()),
        );
    }

    public function test_the_lottery_is_optional(): void
    {
        $this->configure(without: ['lottery']);
        @$this->visit($this->newRequest());

        $this->assertSame([], $this->logged);
    }

    public function test_login_keeps_the_cart_and_changes_the_csrf_token(): void
    {
        $token = null;
        $id = $this->sessionId($this->visit($this->newRequest(), static function (Session $session) use (&$token): void {
            $session->put('cart', [1]);
            $token = $session->token();
        }));
        $new = $this->sessionId($this->visit(
            $this->newRequest(['sid' => $id]),
            fn () => $this->guard()->login($this->user()),
        ));

        $this->assertSame([1], $this->stored($new, 'cart'));
        $this->assertNotSame($token, $this->stored($new, '_token'));
        $this->assertFileDoesNotExist("{$this->files}/$id");
    }

    public function test_a_request_that_ends_after_login_does_not_replace_the_new_cookie(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest()));

        $slow = $this->visit($this->newRequest(['sid' => $id]), function () use ($id): void {
            $this->visit($this->newRequest(['sid' => $id]), fn () => $this->guard()->login($this->user()));
        });

        $this->assertSame([], $slow->headers->getCookies());
        $this->assertFileDoesNotExist("{$this->files}/$id");
    }

    public function test_redirect_back_ignores_json_requests(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(uri: '/form')));
        $this->visit($this->newRequest(['sid' => $id], '/api/books', headers: ['accept' => 'application/json']));

        $this->assertSame('http://app.test/form', $this->targetUrl($this->visit(
            $this->newRequest(['sid' => $id], '/save', 'POST'),
            static fn () => Response::redirect()->back(),
        )));
    }

    public function test_data_and_cookie_are_kept_when_the_action_throws(): void
    {
        $app = App::getInstance();
        $app->singleton('http.handle_exception', fn () => new class {
            public function render(): Response
            {
                return new Response('error', 500);
            }
        });

        $response = (new HandleException($app))->handle(
            $this->newRequest(),
            fn (Request $request) => $this->visit($request, static function (Session $session): void {
                $session->put('attempts', 1);
                throw new \RuntimeException('x');
            }),
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(1, $this->stored($this->sessionId($response), 'attempts'));
    }

    public function test_an_exception_without_a_session(): void
    {
        $app = App::getInstance();
        $app->singleton('http.handle_exception', fn () => new class {
            public function render(): Response
            {
                return new Response('error', 500);
            }
        });

        $response = (new HandleException($app))->handle($this->newRequest(), static fn () => throw new \RuntimeException('x'));
        $this->assertSame([], $response->headers->getCookies());

        $ok = (new HandleException($app))->handle($this->newRequest(), static fn () => new Response('fine'));
        $this->assertSame('fine', $ok->getContent());
    }

    public function test_a_cookie_without_domain_can_be_removed_with_the_framework_error_handler(): void
    {
        $this->withFrameworkErrorHandler(function (): void {
            $headers = (new Response())->withCookie('a', '1')->withCookie('b', '2')->headers;
            $headers->removeCookie('a');
            $this->assertSame(['b'], \array_map(static fn ($cookie) => $cookie->getName(), $headers->getCookies()));
            $headers->removeCookie('b');
            $this->assertSame([], $headers->getCookies());
            $this->assertFalse($headers->has('set-cookie'));
        });
    }

    public function test_the_browser_keeps_its_cookie_when_the_new_session_cannot_be_saved(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(), static fn (Session $session) => $session->put('cart', [1])));

        $response = $this->visit($this->newRequest(['sid' => $id]), function (Session $session): void {
            $this->guard()->login($this->user());
            $session->put('closure', static fn () => 1);
        });

        $this->assertCount(1, $this->logged);
        $this->assertSame([], $response->headers->getCookies());
        $this->assertSame([1], $this->stored($id, 'cart'));
    }

    public function test_a_session_does_not_expire_while_a_request_is_running(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(), static fn (Session $session) => $session->put('login', 7)));
        \touch("{$this->files}/$id", \time() - 7199);

        $this->visit($this->newRequest(['sid' => $id]), static function (Session $session): void {
            \sleep(2);
            $session->put('answer', 42);
        });

        $this->assertSame(7, $this->stored($id, 'login'));
        $this->assertSame(42, $this->stored($id, 'answer'));
    }

    public function test_the_cookie_is_sent_when_only_the_cleaning_fails(): void
    {
        $this->configure(['lottery' => [1, 0]]);
        $id = $this->sessionId($this->visit($this->newRequest(), static fn (Session $session) => $session->put('a', 1)));

        $this->assertStringStartsWith('error: Old sessions could not be deleted: ', $this->logged[0]);
        $this->configure();
        $this->assertSame(1, $this->stored($id, 'a'));
    }

    public function test_a_request_sent_with_the_old_cookie_after_login_does_not_replace_the_new_one(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest()));
        $this->visit($this->newRequest(['sid' => $id]), fn () => $this->guard()->login($this->user()));

        $late = $this->visit($this->newRequest(['sid' => $id]), static fn (Session $session) => $session->put('a', 1));
        $this->assertSame([], $late->headers->getCookies());
        $this->assertFileDoesNotExist("{$this->files}/$id");

        // But the user can still log in with it: the id changes.
        $new = $this->sessionId($this->visit(
            $this->newRequest(['sid' => $id]),
            fn () => $this->guard()->login($this->user()),
        ));
        $this->visit($this->newRequest(['sid' => $new]), fn () => $this->assertNotNull($this->guard()->user()));
    }

    public function test_a_request_saving_during_logout_does_not_bring_the_login_back(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(), fn () => $this->guard()->login($this->user())));

        $this->visit($this->newRequest(['sid' => $id]), function (Session $session) use ($id): void {
            $session->put('answer', 42);
            $this->visit($this->newRequest(['sid' => $id]), function (Session $session): void {
                $this->guard()->logout();
                $session->invalidate();
            });
        });

        $this->visit($this->newRequest(['sid' => $id]), fn () => $this->assertNull($this->guard()->user()));
    }

    private function user(): Authenticatable
    {
        return new class implements Authenticatable {
            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return 7;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): ?string
            {
                return null;
            }
        };
    }

    private function guard(): SessionDriver
    {
        $provider = $this->createStub(UserProvider::class);
        $provider->method('retrieveById')->willReturnCallback(fn (mixed $id) => $id === 7 ? $this->user() : null);

        return new SessionDriver('web', $provider);
    }
}

final class RedirectingDTO extends ValidatedDTO
{
    public static function failedValidation(Request $request, ValidationException $th): Response
    {
        return Response::redirect()->back()->withErrors($th->getErrors());
    }
}
