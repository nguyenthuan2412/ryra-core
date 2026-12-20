<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Contracts\UserProvider;
use Ryra\Core\Auth\Drivers\SessionDriver;
use Ryra\Core\Http\Exception\TokenMismatchException;
use Ryra\Core\Http\Request;
use Ryra\Core\Http\Response;
use Ryra\Core\Middleware\VerifyCsrfToken;
use Ryra\Core\Session\Session;
use Ryra\Core\Twig\Extension\CsrfExtension;
use Ryra\Core\Twig\Extension\OldInputExtension;
use Ryra\Core\Twig\Middleware\ShareErrorsFromSession;
use Ryra\Core\Twig\TwigEnvironment;
use Twig\Loader\ArrayLoader;

/**
 * The parts of the framework that use the session: CSRF, the session guard, redirects and Twig.
 */
final class SessionConsumersTest extends TestCase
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

    /* ---------------- CSRF ---------------- */

    private function csrf(Request $request): string
    {
        return $this->visit($request, fn () => (new VerifyCsrfToken())->handle($request, static fn () => new Response('passed')))
            ->getContent();
    }

    /** @return array{0: string, 1: string} [session id, token] */
    private function openForm(): array
    {
        $token = '';
        $id = $this->sessionId($this->visit($this->newRequest(), static function (Session $session) use (&$token): void {
            $token = $session->token();
        }));

        return [$id, $token];
    }

    public function test_csrf_accepts_the_token_from_every_place(): void
    {
        [$id, $token] = $this->openForm();

        foreach (['x-csrf-token', 'x-xsrf-token'] as $header) {
            $this->assertSame('passed', $this->csrf($this->newRequest(['sid' => $id], '/', 'POST', [$header => $token])));
        }
        foreach (['_token', '_csrf'] as $field) {
            $request = $this->newRequest(['sid' => $id], '/', 'PUT');
            $request->request->set($field, $token);
            $this->assertSame('passed', $this->csrf($request));
        }
    }

    public function test_csrf_does_not_check_reads(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $this->assertSame('passed', $this->csrf($this->newRequest(method: $method)));
        }
    }

    #[DataProvider('writeMethods')]
    public function test_csrf_refuses_a_missing_wrong_or_array_token(string $method): void
    {
        [$id] = $this->openForm();
        $array = $this->newRequest(['sid' => $id], '/', $method);
        $array->request->set('_token', ['x']);
        $requests = [
            $array,
            $this->newRequest(['sid' => $id], '/', $method),
            $this->newRequest(['sid' => $id], '/', $method, ['x-csrf-token' => '']),
            $this->newRequest(['sid' => $id], '/', $method, ['x-csrf-token' => 'wrong']),
        ];

        foreach ($requests as $request) {
            $this->request = $request;
            (new \ReflectionProperty(App::class, 'scopedInstances'))->setValue(App::getInstance(), []);
            try {
                $this->csrf($request);
                $this->fail('The request must be refused.');
            } catch (TokenMismatchException $e) {
                $this->assertSame(419, $e->getStatusCode());
            }
        }
    }

    public static function writeMethods(): array
    {
        return [['POST'], ['PUT'], ['PATCH'], ['DELETE']];
    }

    public function test_csrf_refuses_writes_without_a_session(): void
    {
        $this->expectException(TokenMismatchException::class);
        (new VerifyCsrfToken())->handle($this->newRequest(method: 'POST'), static fn () => new Response());
    }

    public function test_csrf_refuses_the_token_known_before_login(): void
    {
        [$id, $token] = $this->openForm();
        $new = $this->sessionId($this->visit($this->newRequest(['sid' => $id]), fn () => $this->guard()->login($this->user())));

        $this->expectException(TokenMismatchException::class);
        $this->csrf($this->newRequest(['sid' => $new], '/', 'POST', ['x-csrf-token' => $token]));
    }

    /* ---------------- session guard ---------------- */

    public function test_attempt_logs_in_only_with_valid_credentials(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(), function (): void {
            $guard = $this->guard();
            $this->assertFalse($guard->attempt(['password' => 'wrong']));
            $this->assertTrue($guard->guest());
            $this->assertTrue($guard->attempt(['password' => 'right']));
            $this->assertSame(7, $guard->id());
        }));

        $this->visit($this->newRequest(['sid' => $id]), fn () => $this->assertSame(7, $this->guard()->id()));
    }

    public function test_once_does_not_store_the_user(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(), function (): void {
            $guard = $this->guard();
            $this->assertFalse($guard->once(['password' => 'wrong']));
            $this->assertFalse($guard->isOnce());
            $this->assertTrue($guard->once(['password' => 'right']));
            $this->assertTrue($guard->isOnce());
            $this->assertSame(7, $guard->id());
        }));

        $this->visit($this->newRequest(['sid' => $id]), fn () => $this->assertNull($this->guard()->user()));
    }

    public function test_login_using_id(): void
    {
        $this->visit($this->newRequest(), function (): void {
            $guard = $this->guard();
            $this->assertNull($guard->loginUsingId(8));
            $this->assertNull($guard->user());
            $this->assertSame(7, $guard->loginUsingId(7)->getAuthIdentifier());
            $this->assertSame(7, $guard->id());
        });
    }

    public function test_logout_deletes_the_login_everywhere_and_keeps_the_cart(): void
    {
        $id = $this->sessionId($this->visit($this->newRequest(), function (Session $session): void {
            $session->put('cart', [1]);
            $this->guard()->login($this->user());
        }));

        $new = null;
        // A request of the same browser saves at the same time as the logout.
        $this->visit($this->newRequest(['sid' => $id]), function (Session $session) use ($id, &$new): void {
            $session->put('answer', 42);
            $new = $this->sessionId($this->visit($this->newRequest(['sid' => $id]), function (): void {
                $guard = $this->guard();
                $guard->logout();
                $this->assertNull($guard->user());
                $this->assertFalse($guard->isOnce());
            }));
        });

        $this->assertNotSame($id, $new);
        foreach ([$id, $new] as $cookie) {
            $this->visit($this->newRequest(['sid' => $cookie]), fn () => $this->assertNull($this->guard()->user()));
        }
        $this->visit($this->newRequest(['sid' => $new]), fn (Session $session) => $this->assertSame([1], $session->get('cart')));
    }

    public function test_guards_have_their_own_key(): void
    {
        $this->visit($this->newRequest(), function (): void {
            $this->guard('web')->login($this->user());
            $this->assertNull($this->guard('admin')->user());
            $this->assertSame('admin_id', $this->guard('admin', ['session_key' => 'admin_id'])->sessionKey());
        });
    }

    public function test_the_guard_without_the_session_service(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, null);
        $guard = $this->guard();

        $this->assertNull($guard->user());
        $guard->login($this->user());
        $this->assertSame(7, $guard->id());
        $guard->logout();
        $this->assertNull($guard->user());
    }

    private function guard(string $name = 'web', array $config = []): SessionDriver
    {
        $provider = $this->createStub(UserProvider::class);
        $provider->method('retrieveById')->willReturnCallback(fn (mixed $id) => $id === 7 ? $this->user() : null);
        $provider->method('retrieveByCredentials')->willReturn($this->user());
        $provider->method('validateCredentials')->willReturnCallback(
            static fn (Authenticatable $user, array $credentials) => $credentials['password'] === 'right',
        );

        return new SessionDriver($name, $provider, $config);
    }

    private function user(): Authenticatable
    {
        $user = $this->createStub(Authenticatable::class);
        $user->method('getAuthIdentifier')->willReturn(7);

        return $user;
    }

    /* ---------------- redirects ---------------- */

    public function test_back_without_history_goes_to_the_home_page(): void
    {
        $response = $this->visit($this->newRequest(method: 'POST'), static fn () => Response::redirect()->back());

        $this->assertSame('/', $this->targetUrl($response));
        $this->assertSame('/', $response->headers->get('Location'));
    }

    public function test_with_input_keeps_the_form_without_files_and_passwords(): void
    {
        $file = $this->root . '/a.txt';
        \file_put_contents($file, 'x');
        $request = $this->newRequest(uri: '/save', method: 'POST');
        $request->query->set('page', '2');
        foreach ([
            'email' => 'a@b.c', 'password' => 'secret-1', 'password_confirmation' => 'secret-1',
            'current_password' => 'secret-2', '_token' => 'secret-3',
        ] as $name => $value) {
            $request->request->set($name, $value);
        }
        $request->files->set('avatar', ['name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => $file, 'error' => 0, 'size' => 1]);

        $id = $this->sessionId($this->visit(
            $request,
            static fn () => Response::redirect('/form')->withErrors(['email' => ['Sai']])->withInput(),
        ));

        $this->assertSame([], $this->logged);
        $this->visit($this->newRequest(['sid' => $id]), function (Session $session): void {
            $this->assertSame(['page' => '2', 'email' => 'a@b.c'], $session->getOldInput());
            $this->assertSame(['email' => ['Sai']], $session->getErrors());
        });
    }

    /* ---------------- Twig ---------------- */

    private function render(string $template, ?TwigEnvironment $twig = null): string
    {
        $twig ??= new TwigEnvironment(new ArrayLoader());
        $twig->addExtension(new CsrfExtension());
        $twig->addExtension(new OldInputExtension());

        return $twig->createTemplate($template)->render();
    }

    public function test_twig_csrf_functions_print_the_token_of_the_session(): void
    {
        $this->visit($this->newRequest(), function (Session $session): void {
            $field = "<input type='hidden' name='%s' value='{$session->token()}' />";

            $this->assertSame($session->token(), $this->render('{{ csrf_value() }}'));
            $this->assertSame(\sprintf($field, '_token'), $this->render('{{ csrf_token() }}'));
            $this->assertSame(\sprintf($field, '_csrf'), $this->render("{{ '_csrf'|csrf_token }}"));
        });
    }

    public function test_twig_old_input_is_escaped(): void
    {
        $id = $this->sessionId($this->visit(
            $this->newRequest(),
            static fn (Session $session) => $session->flashInput(['name' => '<b>An</b>']),
        ));

        $this->visit($this->newRequest(['sid' => $id]), function (): void {
            $this->assertSame('&lt;b&gt;An&lt;/b&gt;||', $this->render("{{ old('name') }}|{{ 'missing'|old }}|"));
        });
    }

    public function test_twig_errors_variable(): void
    {
        $id = $this->sessionId($this->visit(
            $this->newRequest(),
            static fn (Session $session) => $session->setErrors(['email' => ['Sai']]),
        ));
        $template = '{{ errors.email[0] ?? "none" }}';

        $render = fn (Request $request): string => (new ShareErrorsFromSession($twig = new TwigEnvironment(new ArrayLoader())))
            ->handle($request, fn () => new Response($this->render($template, $twig)))
            ->getContent();

        $request = $this->newRequest(['sid' => $id]);
        $this->visit($request, fn () => $this->assertSame('Sai', $render($request)));
        $request = $this->newRequest(['sid' => $id]);
        $this->visit($request, fn () => $this->assertSame('none', $render($request)));
        $this->assertSame('none', $render($this->newRequest()), 'a route without StartSession');
    }
}
