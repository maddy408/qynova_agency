<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Deliberately minimal - no dependency injection container, no annotation
 * routing. The backend has a handful of auth endpoints right now; this gets
 * revisited (or replaced) once Phase 11 adds the full business-module API
 * surface and the route count actually justifies more machinery.
 */
final class Router
{
    /** @var list<array{0: string, 1: string, 2: callable}> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->routes[] = ['GET', $path, $handler];
    }

    public function post(string $path, callable $handler): void
    {
        $this->routes[] = ['POST', $path, $handler];
    }

    /**
     * @return array{status: int, body: array<string,mixed>}
     */
    public function dispatch(string $method, string $path): array
    {
        foreach ($this->routes as [$routeMethod, $routePath, $handler]) {
            if ($routeMethod !== $method) {
                continue;
            }

            $params = $this->match($routePath, $path);
            if ($params !== null) {
                return $handler($params);
            }
        }

        return ['status' => 404, 'body' => ['error' => 'Not Found']];
    }

    /** @return array<string,string>|null */
    private function match(string $routePath, string $path): ?array
    {
        $routeParts = explode('/', trim($routePath, '/'));
        $pathParts = explode('/', trim($path, '/'));

        if (count($routeParts) !== count($pathParts)) {
            return null;
        }

        $params = [];
        foreach ($routeParts as $i => $part) {
            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                $params[substr($part, 1, -1)] = $pathParts[$i];
                continue;
            }

            if ($part !== $pathParts[$i]) {
                return null;
            }
        }

        return $params;
    }
}
