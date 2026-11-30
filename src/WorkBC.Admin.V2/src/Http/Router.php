<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Http;

/** Minimal method + path router. Path segments in braces become route parameters. */
final class Router
{
    /** @var list<array{method:string, regex:string, handler:callable, minRole:?string}> */
    private array $routes = [];

    /** @param ?string $minRole null = public route, otherwise one of Roles::* (minimum access level) */
    public function add(string $method, string $pattern, callable $handler, ?string $minRole): void
    {
        $regex = preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = ['method' => $method, 'regex' => '#^' . $regex . '$#', 'handler' => $handler, 'minRole' => $minRole];
    }

    /** @return array{handler:callable, minRole:?string}|null */
    public function match(Request $request): ?array
    {
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $matches)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }
            $request->routeParams = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

            return ['handler' => $route['handler'], 'minRole' => $route['minRole']];
        }
        if ($pathMatched) {
            throw new HttpException(405, 'Method not allowed');
        }

        return null;
    }
}
