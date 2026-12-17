<?php
declare(strict_types=1);

namespace App\Core;

use App\Controllers\Controller;

/**
 * Matches a request to one route and runs it. Routes are declared in app/routes.php.
 * A route is [method, path, handler, options]:
 *   ['GET', '/menu/items/{id}', [MenuController::class, 'show'], ['roles' => ['customer']]]
 * Options:
 *   roles  roles allowed on the route. Missing or empty means open to everyone.
 *   guest  only for visitors who are not signed in.
 *   csrf   set to false for server-to-server calls that carry their own signature.
 *   password_change  reachable while a first password change is still pending.
 */
final class Router
{
    /** @var list<array{method:string, regex:string, params:list<string>, handler:mixed, options:array}> */
    private array $routes = [];

    public function __construct(array $definitions)
    {
        foreach ($definitions as $definition) {
            [$method, $path, $handler] = $definition;
            $this->add($method, $path, $handler, $definition[3] ?? []);
        }
    }

    private function add(string $method, string $path, mixed $handler, array $options): void
    {
        $params = [];
        $regex = preg_replace_callback(
            '/\{([A-Za-z_][A-Za-z0-9_]*)\}/',
            function (array $match) use (&$params): string {
                $params[] = $match[1];
                return '([^/]+)';
            },
            '/' . trim($path, '/')
        );
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'params' => $params,
            'handler' => $handler,
            'options' => $options,
        ];
    }

    public function dispatch(Request $request): Response
    {
        // HEAD is a GET without a body.
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $match)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $pathMatched = true;
                continue;
            }
            $params = [];
            foreach ($route['params'] as $index => $name) {
                $params[$name] = rawurldecode($match[$index + 1]);
            }
            return $this->run($route, $params, $request);
        }
        throw new HttpException($pathMatched ? 405 : 404);
    }

    private function run(array $route, array $params, Request $request): Response
    {
        $options = $route['options'];
        if (!empty($options['guest'])) {
            Auth::requireGuest();
        }
        if (!empty($options['roles'])) {
            $signedIn = Auth::require($options['roles']);
            \App\Services\PermissionService::enforce($signedIn, $request->path);
            $this->enforcePasswordChange($options, $request);
        }
        if ($request->method !== 'GET' && ($options['csrf'] ?? true) !== false) {
            Csrf::verify($request);
        }

        $handler = $route['handler'];
        if (is_array($handler)) {
            [$class, $action] = $handler;
            $controller = new $class();
            if (!$controller instanceof Controller) {
                throw new \LogicException("$class must extend Controller");
            }
            $result = $controller->call($action, $request, array_values($params));
        } else {
            $result = $handler($request, ...array_values($params));
        }
        return $result instanceof Response ? $result : Response::html((string) $result);
    }

    /**
     * An account created by an Admin starts with a temporary password. Nothing else opens
     * until a new one is set (P1-AUTH-05).
     */
    private function enforcePasswordChange(array $options, Request $request): void
    {
        $user = Auth::user();
        if (!(int) ($user['must_change_password'] ?? 0) || !empty($options['password_change'])) {
            return;
        }
        if ($request->wantsJson()) {
            throw new HttpException(403, 'Set a new password before continuing.', 'password_change_required');
        }
        throw new RedirectException(App::url('/change-password'));
    }
}
