<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc;

use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use Ryra\Core\App;
use Ryra\Core\JsonRpc\Attributes\JsonRpcController;
use Ryra\Core\JsonRpc\Attributes\JsonRpcMethod;
use Ryra\Core\JsonRpc\Controller\ArgumentBinder;
use Ryra\Core\JsonRpc\Controller\ControllerMethod;
use Ryra\Core\JsonRpc\Exception\MethodNotFoundException;
use Ryra\Core\JsonRpc\Message\Notification;
use Ryra\Core\JsonRpc\Message\Request;

class MethodRegistry
{
    /** @var array<string, callable> */
    private array $handlers = [];

    /** @var array<string, ControllerMethod> */
    private array $controllerMethods = [];

    /** @var array<class-string, true> */
    private array $controllers = [];

    /** @var (\Closure(class-string): object)|null */
    private ?\Closure $resolver = null;

    public function __construct(
        ?callable $resolver = null,
        private ArgumentBinder $binder = new ArgumentBinder(),
    ) {
        $this->resolver = $resolver !== null ? $resolver(...) : null;
    }

    public function on(string $method, callable $handler): static
    {
        if ($method === '') {
            throw new InvalidArgumentException('JSON-RPC method name cannot be empty.');
        }

        $this->handlers[$method] = $handler;

        return $this;
    }

    public function registerControllers(string|array $controllers): static
    {
        foreach ((array) $controllers as $controller) {
            $this->registerController($controller);
        }

        return $this;
    }

    /**
     * Scan a controller class for #[JsonRpcNamespace]/#[JsonRpcController] and #[JsonRpcMethod] attributes.
     */
    public function registerController(string $controllerClass): static
    {
        if (!\class_exists($controllerClass)) {
            throw new InvalidArgumentException("JSON-RPC controller \"{$controllerClass}\" does not exist.");
        }

        if (isset($this->controllers[$controllerClass])) {
            return $this;
        }

        $reflection = new ReflectionClass($controllerClass);

        /** @var ReflectionAttribute|null $controllerAttribute */
        $controllerAttribute = $reflection->getAttributes(JsonRpcController::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;
        /** @var JsonRpcController $controllerMeta */
        $controllerMeta = $controllerAttribute !== null
            ? $controllerAttribute->newInstance()
            : new JsonRpcController();

        foreach ($reflection->getMethods() as $method) {
            $methodAttribute = $method->getAttributes(JsonRpcMethod::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;
            if ($methodAttribute === null) {
                continue;
            }

            /** @var JsonRpcMethod $methodMeta */
            $methodMeta = $methodAttribute->newInstance();
            $fullName = $controllerMeta->methodName($method->getName());

            if ($fullName === '') {
                throw new InvalidArgumentException("JSON-RPC method name for {$controllerClass}::{$method->getName()} cannot be empty.");
            }

            if (isset($this->handlers[$fullName]) || isset($this->controllerMethods[$fullName])) {
                throw new InvalidArgumentException("JSON-RPC method \"{$fullName}\" is already registered.");
            }

            $this->controllerMethods[$fullName] = new ControllerMethod(
                name: $fullName,
                controller: $controllerClass,
                method: $method->getName(),
                attribute: $methodMeta,
                reflection: $method,
                controllerAttribute: $controllerMeta,
            );
        }

        $this->controllers[$controllerClass] = true;

        return $this;
    }

    public function has(string $method): bool
    {
        return isset($this->handlers[$method]) || isset($this->controllerMethods[$method]);
    }

    public function get(string $method): ?callable
    {
        return $this->handlers[$method] ?? null;
    }

    public function getControllerMethod(string $method): ?ControllerMethod
    {
        return $this->controllerMethods[$method] ?? null;
    }

    /**
     * @return array<string, ControllerMethod>
     */
    public function controllerMethods(): array
    {
        return $this->controllerMethods;
    }

    /**
     * @return string[]
     */
    public function methods(): array
    {
        return \array_values(\array_unique([
            ...\array_keys($this->handlers),
            ...\array_keys($this->controllerMethods),
        ]));
    }

    public function dispatch(string $method, array $params, Request|Notification $message): mixed
    {
        if (isset($this->handlers[$method])) {
            return ($this->handlers[$method])($params, $message);
        }

        $controllerMethod = $this->controllerMethods[$method] ?? null;
        if ($controllerMethod === null) {
            throw new MethodNotFoundException($method);
        }

        $instance = $this->resolve($controllerMethod->controller);
        $arguments = $this->binder->bind($controllerMethod->reflection, $params, $message);

        return $controllerMethod->reflection->invokeArgs($instance, $arguments);
    }

    private function resolve(string $class): object
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($class);
        }

        $app = App::getInstance();

        return $app->has($class) ? $app->get($class) : App::make($class);
    }
}
