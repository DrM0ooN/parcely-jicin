<?php

declare(strict_types=1);

namespace ParcelMap\Http;

use Closure;

/**
 * Maps "GET /api/parcels/{id}" style routes to handlers.
 *
 * A handler receives the Request and the values of the {placeholders} and
 * returns a Response. This is all the routing the application needs, so a
 * framework would add more code than it saves.
 */
final class Router
{
    /** @var list<array{regex: string, handler: Closure(Request, array<string, string>): Response}> */
    private array $routes = [];

    /**
     * @param Closure(Request, array<string, string>): Response $handler
     */
    public function get(string $pattern, Closure $handler): void
    {
        $this->routes[] = ['regex' => $this->compile($pattern), 'handler' => $handler];
    }

    public function dispatch(Request $request): Response
    {
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return Response::error(405, 'Method not allowed');
        }

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $request->path, $matches) === 1) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

                return ($route['handler'])($request, $params);
            }
        }

        return Response::error(404, 'Not found');
    }

    /** Turns "/tiles/{z}/{x}/{y}.mvt" into a regex with one named group per placeholder. */
    private function compile(string $pattern): string
    {
        $regex = preg_replace_callback(
            '/\\\\\{([a-z_]+)\\\\\}/i',
            static fn (array $match): string => '(?P<' . $match[1] . '>[^/]+?)',
            preg_quote($pattern, '#'),
        );

        return '#^' . $regex . '$#';
    }
}
