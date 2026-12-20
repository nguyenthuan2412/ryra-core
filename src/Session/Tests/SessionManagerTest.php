<?php

declare(strict_types=1);

namespace Ryra\Core\Session\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Contracts\Session\SessionHandler;
use Ryra\Core\Session\Facade\Session as SessionFacade;
use Ryra\Core\Session\FileSessionHandler;
use Ryra\Core\Session\NullSessionHandler;
use Ryra\Core\Session\SessionManager;

final class SessionManagerTest extends TestCase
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

    private function manager(): SessionManager
    {
        return App::service('session.manager');
    }

    public function test_services(): void
    {
        $this->assertSame($this->manager(), App::service(SessionManager::class));
        $this->assertSame($this->manager()->driver(), App::service('session'));
        $this->assertSame(App::service('session')->getId(), SessionFacade::getId());
    }

    public function test_each_request_has_its_own_session(): void
    {
        $first = App::service('session');
        $this->newRequest();

        $this->assertNotSame($first, App::service('session'));
        $this->assertNotSame($first->getId(), App::service('session')->getId());
    }

    public function test_drivers(): void
    {
        $manager = $this->manager();

        $this->assertInstanceOf(FileSessionHandler::class, $manager->driver()->getHandler());
        $this->assertSame($manager->driver(), $manager->driver('file'));
        $this->assertInstanceOf(FileSessionHandler::class, $manager->driver('native')->getHandler());
        $this->assertInstanceOf(NullSessionHandler::class, $manager->driver('null')->getHandler());
    }

    public function test_the_session_uses_the_configured_cookie_and_serialization(): void
    {
        $id = \str_repeat('a', 40);
        $this->configure(['cookie' => 'my_session', 'serialization' => 'json']);
        $this->newRequest(['my_session' => $id]);

        $session = $this->manager()->driver();
        $this->assertSame('my_session', $session->getName());
        $this->assertSame($id, $session->getId());

        $session->start();
        $session->put('a', 1);
        $session->save();
        $this->assertJson(\file_get_contents("{$this->files}/$id"));
    }

    public function test_an_unknown_driver_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Driver [memcached] not supported.');
        $this->manager()->driver('memcached');
    }

    public function test_without_a_configured_driver(): void
    {
        $this->configure(without: ['driver']);
        $this->assertNull($this->manager()->getDefaultDriver());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unable to resolve NULL driver for [' . SessionManager::class . '].');
        $this->manager()->driver();
    }

    public function test_block_settings(): void
    {
        $manager = $this->manager();
        $this->assertFalse($manager->shouldBlock());
        $this->assertNull($manager->blockDriver());
        $this->assertSame(10, $manager->defaultRouteBlockLockSeconds());
        $this->assertSame(10, $manager->defaultRouteBlockWaitSeconds());

        $this->configure(['block' => true, 'block_store' => 'redis', 'block_lock_seconds' => 3, 'block_wait_seconds' => 4]);
        $manager = $this->manager();
        $this->assertTrue($manager->shouldBlock());
        $this->assertSame('redis', $manager->blockDriver());
        $this->assertSame(3, $manager->defaultRouteBlockLockSeconds());
        $this->assertSame(4, $manager->defaultRouteBlockWaitSeconds());
    }

    public function test_set_default_driver(): void
    {
        $manager = $this->manager();
        $manager->setDefaultDriver('null');

        $this->assertSame('null', $manager->getDefaultDriver());
        $this->assertInstanceOf(NullSessionHandler::class, $manager->driver()->getHandler());
    }

    /**
     * env('SESSION_DRIVER') turns the documented value "null" into PHP null.
     */
    public function test_the_documented_null_driver_from_the_env_file(): void
    {
        $_SERVER['SESSION_DRIVER'] = 'null';
        try {
            $this->configure(['driver' => env('SESSION_DRIVER', 'file')]);
        } finally {
            unset($_SERVER['SESSION_DRIVER']);
        }

        $this->assertInstanceOf(NullSessionHandler::class, $this->manager()->driver()->getHandler());
    }

    public function test_the_session_handler_contract_resolves_to_a_handler(): void
    {
        $this->assertInstanceOf(SessionHandler::class, App::service(SessionHandler::class));
    }

    public function test_set_default_driver_is_not_shared_with_other_requests(): void
    {
        $this->manager()->setDefaultDriver('null');
        $this->newRequest();

        $this->assertSame('file', $this->manager()->getDefaultDriver());
    }
}
