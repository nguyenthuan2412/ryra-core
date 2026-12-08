<?php

namespace Ryra\Core\Route\Versioning;

use Ryra\Core\Route\Route;

/**
 * Multiple versions use the same (method, uri) - case versioning follows
 * header/media type/custom. FastRoute only keeps one handler per uri so
 * The actual handler is this object, choosing the route according to version is done in the dispatcher.
 */
class VersionedRoutes
{
    /**
     * @var array<int, Route>
     */
    protected array $routes = [];

    public function __construct(?Route $route = null)
    {
        if ($route !== null) {
            $this->add($route);
        }
    }

    public function add(Route $route): static
    {
        $this->routes[] = $route;

        return $this;
    }

    /**
     * @return array<int, Route>
     */
    public function all(): array
    {
        return $this->routes;
    }

    public function first(): ?Route
    {
        return $this->routes[0] ?? null;
    }

    /**
     * Choose a route that matches the version of the request.
     *
     * @param array<int, string>|string|null $versions null = does not match by version
     */
    public function match(array|string|null $versions): ?Route
    {
        if ($versions === null) {
            return $this->first();
        }

        foreach ((array) $versions as $version) {
            foreach ($this->routes as $route) {
                if ($route->getVersion() === (string) $version) {
                    return $route;
                }
            }
        }

        foreach ($this->routes as $route) {
            if ($route->isVersionNeutral()) {
                return $route;
            }
        }

        return null;
    }
}
