<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

/**
 * Small regex router. Route options:
 *  - auth (bool, default true): requires a signed-in user
 *  - module (string): the route answers 404 while that module is off
 *  - can (string): ability required (see Auth::can)
 *  - stateless (bool): no session cookie and no CSRF check; the controller authenticates
 *    the request itself (OAuth endpoints and the MCP endpoint, called by machines). CORS is allowed.
 *  - integration (bool): signed server-to-server API of the CRM integration. Like stateless,
 *    but without CORS and with JSON error bodies (see App::respond).
 *  - module => null: skips the module switch, so the controller can answer itself when the module is off.
 * Path params: {id} and any name ending in "id" match digits; others match one segment.
 */
final class Router
{
    /** @var list<array{method: string, regex: string, params: list<string>, handler: array{0: class-string, 1: string}, options: array<string, mixed>}> */
    private array $routes = [];
    /** @var list<array<string, mixed>> */
    private array $groupStack = [];

    /** @param array{0: class-string, 1: string} $handler */
    public function get(string $path, array $handler, array $options = []): void
    {
        $this->add('GET', $path, $handler, $options);
    }

    /** @param array{0: class-string, 1: string} $handler */
    public function post(string $path, array $handler, array $options = []): void
    {
        $this->add('POST', $path, $handler, $options);
    }

    /** @param array{0: class-string, 1: string} $handler */
    public function delete(string $path, array $handler, array $options = []): void
    {
        $this->add('DELETE', $path, $handler, $options);
    }

    /**
     * Options of the first route whose path matches, whatever the method
     * (used before dispatch to decide on sessions and CORS preflight).
     *
     * @return array<string, mixed>|null
     */
    public function optionsFor(string $path): ?array
    {
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path)) {
                return $route['options'];
            }
        }
        return null;
    }

    /** @param Closure(Router): void $routes */
    public function group(array $options, Closure $routes): void
    {
        $this->groupStack[] = $options;
        $routes($this);
        array_pop($this->groupStack);
    }

    /** @return array{handler: array{0: class-string, 1: string}, params: array<string, string>, options: array<string, mixed>}|null */
    public function match(string $method, string $path, bool &$methodNotAllowed = false): ?array
    {
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $m)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $methodNotAllowed = true;
                continue;
            }
            $params = [];
            foreach ($route['params'] as $i => $name) {
                $params[$name] = $m[$i + 1];
            }
            return ['handler' => $route['handler'], 'params' => $params, 'options' => $route['options']];
        }
        return null;
    }

    private function add(string $method, string $path, array $handler, array $options): void
    {
        $prefix = '';
        $merged = ['auth' => true];
        foreach ($this->groupStack as $group) {
            $prefix .= $group['prefix'] ?? '';
            $merged = array_merge($merged, array_diff_key($group, ['prefix' => true]));
        }
        $merged = array_merge($merged, $options);
        $full = '/' . trim($prefix . $path, '/');

        $params = [];
        $regex = preg_replace_callback('/\{([a-zA-Z_]+)\}/', function (array $m) use (&$params): string {
            $params[] = $m[1];
            return str_ends_with(strtolower($m[1]), 'id') ? '(\d+)' : '([^/]+)';
        }, $full);

        $this->routes[] = [
            'method' => $method,
            'regex' => '#^' . $regex . '$#',
            'params' => $params,
            'handler' => $handler,
            'options' => $merged,
        ];
    }
}
