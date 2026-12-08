<?php

namespace Ryra\Core\Route;

use Ryra\Core\Http\Exception\MethodNotAllowedHttpException;
use Ryra\Core\Database\Attributes\WithoutGlobalScopes;
use Ryra\Core\Http\Exception\NotFoundHttpException;
use Ryra\Core\Middleware\MiddlewareCollection;
use Ryra\Core\Middleware\StackMiddleware;
use Ryra\Core\Database\Attributes\FindBy;
use Ryra\Core\ValidatedDTO\ValidatedDTO;
use FastRoute\Dispatcher\GroupCountBased;
use Ryra\Core\Route\Versioning\VersionedRoutes;
use Ryra\Core\Route\Versioning\VersionResolver;
use Ryra\Core\Database\Model\Model;
use Ryra\Core\Http\Response;
use Ryra\Core\Http\Request;
use Ryra\Core\App;
use ReflectionMethod;
use Ryra\Core\Container\AOP\AopProxy;
use Ryra\Core\Context\Context;
use Ryra\Core\Support\Responsable;

class RouteDispatcher extends GroupCountBased
{
    /**
     * Pre-built middleware + action chain for each route (according to Route's spl_object_id).
     * Build each worker once instead of having to make() each middleware for each request, creating SplStack
     * and nest the closure again. The string does not hold the request's state, so it is shared between coroutines.
     *
     * @var array<int, \Closure(Request): mixed>
     */
    protected array $routeChains = [];

    /**
     * Instance middleware shared in worker (like Express/Fastify/Hyperf):
     * HTTP middleware must be stateless, not storing request data in properties.
     *
     * @var array<string, object>
     */
    protected array $middlewareInstances = [];
    public function __construct(
        RouteCollection $routeCollection,
        protected MiddlewareCollection $middlewareCollection,
        protected ?VersionResolver $versionResolver = null
    )
    {
        parent::__construct($routeCollection->getData());
        $this->versionResolver ??= new VersionResolver();
    }

    public function handle(Request $request): Response
    {
        $routeInfo = $this->dispatch($request->method(), $request->uri());
        switch ($routeInfo[0]) {
            case \FastRoute\Dispatcher::NOT_FOUND:
                $callback = static fn () => throw new NotFoundHttpException();
                $middlewares = $this->middlewareCollection->all();
                break;
            case \FastRoute\Dispatcher::METHOD_NOT_ALLOWED:
                $allowedMethods = $routeInfo[1];
                $callback = static fn () => throw new MethodNotAllowedHttpException($allowedMethods);
                $middlewares = $this->middlewareCollection->all();
                break;
            default:
                $route = $routeInfo[1] instanceof VersionedRoutes
                    ? $routeInfo[1]->match($this->versionResolver->resolve($request))
                    : $routeInfo[1];

                if (is_null($route)) {
                    // Uri matches but no version can serve the request.
                    $callback = static fn () => throw new NotFoundHttpException();
                    $middlewares = $this->middlewareCollection->all();
                    break;
                }

                Context::put('__route.params', $routeInfo[2]);
                Context::put('__route.version', $route->getVersion());
                $request->setRoute($route);
                $response = ($this->routeChains[\spl_object_id($route)] ??= $this->buildRouteChain($route))($request);
                break;
        }

        if (isset($callback)) {
            // 404/405: rare, keep the old pipeline with global middleware.
            $response = (new StackMiddleware)
                ->send($request)
                ->through($middlewares)
                ->then($callback);
        }

        if ($response instanceof Responsable) {
            $response = $response->toResponse();
        }

        if ($response instanceof Response) {
            return $response;
        }
        throw new \UnexpectedValueException('Controller must return a valid Response instance.');
    }

    /**
     * Build the route's processing chain: middleware (external -> internal in order of declaration) then action.
     * The controller is still newly created for each request (right before calling the action).
     */
    protected function buildRouteChain(Route $route): \Closure
    {
        [$class, $method] = $route->getAction();
        $next = function (Request $request) use ($class, $method): mixed {
            $controller = App::make($class);
            return $controller->{$method}(...$this->getParamMethod($controller, $method, $request));
        };

        foreach (\array_reverse($route->getMiddlewares()) as $middleware) {
            $instance = \is_string($middleware)
                ? ($this->middlewareInstances[$middleware] ??= App::make($middleware))
                : $middleware;
            $next = static fn(Request $request): mixed => $instance->handle($request, $next);
        }

        return $next;
    }

    /**
     * Prepare everything that needs Reflection/IO for the routes: proxy (factory + AOP) of the controller,
     * middleware and action parameter analysis. Called when the worker starts so that the first request is empty
     * must do this (and not have multiple coroutines doing it at the same time when the newly created worker is already loaded).
     */
    public function warmUp(RouteCollection $routes): void
    {
        $classes = [];
        foreach ($routes->getRoutes() as $route) {
            $action = $route->getAction();
            if (\is_array($action) && \is_string($action[0] ?? null) && \class_exists($action[0])) {
                $classes[$action[0]] = true;
                if (\is_string($action[1] ?? null) && \method_exists($action[0], $action[1])) {
                    static::$actionParams[$action[0] . '::' . $action[1]] ??= static::analyzeAction($action[0], $action[1]);
                }
            }
            foreach ($route->getMiddlewares() as $middleware) {
                if (\is_string($middleware) && \class_exists($middleware)) {
                    $classes[$middleware] = true;
                }
            }
        }

        foreach (\array_keys($classes) as $class) {
            App::warmUp($class);
        }

        foreach ($routes->getRoutes() as $route) {
            $action = $route->getAction();
            if (\is_array($action) && isset($classes[$action[0] ?? ''])) {
                $this->routeChains[\spl_object_id($route)] ??= $this->buildRouteChain($route);
            }
        }
    }

    /**
     * Describes the parameters of the analyzed action, according to "Controller::method".
     * Reflection only runs the first time an action is encountered in each worker. Subsequent requests only look up the array.
     *
     * @var array<string, list<array{
     *     name: string, type: string, request: bool, model: bool, enum: bool, dto: bool,
     *     findBy: ?string, withoutGlobalScopes: ?array
     * }>>
     */
    protected static array $actionParams = [];

    protected function getParamMethod(object $controller, string $method, Request $request): array
    {
        $routeParams = Context::get('__route.params', []);
        // Controller can be an automatically generated AOP class: analyzed according to the original class.
        $class = $controller instanceof AopProxy ? $controller::AOP_TARGET : $controller::class;
        $params = static::$actionParams[$class . '::' . $method] ??= static::analyzeAction($class, $method);

        $res = [];
        foreach ($params as $param) {
            if ($param['request']) {
                $res[] = $request;
                continue;
            }

            $typeParam = $param['type'];
            if ($param['findBy'] !== null && isset($routeParams[$field = $param['findBy']])) {
                $query = $typeParam::query();
                if ($param['withoutGlobalScopes'] !== null) {
                    $query = $query->withoutGlobalScopes($param['withoutGlobalScopes']);
                }

                $record = $query->where($field, $routeParams[$field])->first();
                if (empty($record)) {
                    throw new NotFoundHttpException;
                }
                $res[] = $record;
                continue;
            }

            if (isset($routeParams[$nameParam = $param['name']])) {
                if ($param['model']) {
                    $query = $typeParam::query();
                    if ($param['withoutGlobalScopes'] !== null) {
                        $query = $query->withoutGlobalScopes($param['withoutGlobalScopes']);
                    }

                    $res[] = $query->findOrFail($routeParams[$nameParam]);
                    continue;
                }

                if ($param['enum']) {
                    try {
                        $val = $typeParam::tryFrom($routeParams[$nameParam]);
                    } catch (\Throwable $th) {
                        $val = null;
                    }
                    if (is_null($val)) {
                        throw new NotFoundHttpException;
                    }

                    $res[] = $val;
                    continue;
                }

                $res[] = $routeParams[$nameParam];
                continue;
            }

            if ($param['dto']) {
                $res[] = new $typeParam(array_merge($request->all(), $routeParams), true);
            }
        }

        return $res;
    }

    /**
     * Parse action parameters once (only read static metadata: type, attribute).
     */
    protected static function analyzeAction(string $class, string $method): array
    {
        $result = [];
        foreach ((new ReflectionMethod($class, $method))->getParameters() as $param) {
            $type = (string) $param->getType();
            $isModel = is_a($type, Model::class, true);

            $findBy = null;
            if ($isModel && !empty($attribute = $param->getAttributes(FindBy::class))) {
                $field = (string) $attribute[0]->newInstance();
                $findBy = $field !== '' ? $field : null;
            }

            $withoutGlobalScopes = null;
            if (!empty($attribute = $param->getAttributes(WithoutGlobalScopes::class))) {
                $withoutGlobalScopes = $attribute[0]->newInstance()->globalScopes;
            }

            $result[] = [
                'name' => $param->getName(),
                'type' => $type,
                'request' => is_a($type, Request::class, true),
                'model' => $isModel,
                'enum' => enum_exists($type),
                'dto' => is_a($type, ValidatedDTO::class, true),
                'findBy' => $findBy,
                'withoutGlobalScopes' => $withoutGlobalScopes,
            ];
        }

        return $result;
    }
}
