<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DomainException;
use App\Core\HttpException;
use App\Core\RedirectException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\View;

/**
 * Base class for page and API controllers. Controllers stay thin: they read input,
 * call one service and return a page or JSON.
 */
abstract class Controller
{
    public function call(string $action, Request $request, array $params): Response
    {
        if (!method_exists($this, $action)) {
            throw new \LogicException(static::class . " has no action $action");
        }
        try {
            $result = $this->$action($request, ...$params);
        } catch (DomainException $e) {
            $result = $this->refused($request, $e->getMessage());
        } catch (ValidationException $e) {
            $result = $this->invalid($request, $e);
        }
        return $result instanceof Response ? $result : Response::html((string) $result);
    }

    /**
     * Renders a template. The layout follows the template's folder:
     * customer/ uses the customer layout, admin/ the admin layout, and so on.
     */
    protected function view(string $template, array $data = [], ?string $layout = null): Response
    {
        $folder = explode('/', $template)[0];
        $layout ??= match ($folder) {
            'auth' => 'auth',
            'customer' => 'customer',
            'admin' => 'admin',
            'counter', 'kitchen', 'tables' => 'staff',
            'errors' => 'error',
            default => 'plain',
        };
        return Response::html(View::render($template, $data, $layout));
    }

    protected function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }

    /** Redirects to an app path such as '/menu'. The message shows as a toast on the next page. */
    protected function redirect(string $path, ?string $message = null, string $type = 'success'): Response
    {
        if ($message !== null) {
            Session::flash('toast', ['type' => $type, 'message' => $message]);
        }
        return Response::redirect(str_starts_with($path, 'http') || str_starts_with($path, App::basePath() . '/') || $path === App::basePath() ? $path : App::url($path));
    }

    /** Back to the page the form was sent from. */
    protected function back(Request $request, string $fallback, ?string $message = null, string $type = 'success'): Response
    {
        return $this->redirect($this->refererPath($request) ?? $fallback, $message, $type);
    }

    protected function refererPath(Request $request): ?string
    {
        $referer = $request->header('Referer');
        if ($referer === null) {
            return null;
        }
        $path = parse_url($referer, PHP_URL_PATH);
        $base = App::basePath();
        if (!is_string($path) || ($base !== '' && $path !== $base && !str_starts_with($path, $base . '/'))) {
            return null;
        }
        $query = parse_url($referer, PHP_URL_QUERY);
        return '/' . ltrim(substr($path, strlen(App::basePath())), '/') . ($query ? '?' . $query : '');
    }

    /** A form failed validation: show the errors next to the fields it came from. */
    protected function invalid(Request $request, ValidationException $e): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['error' => ['code' => 'validation', 'message' => $e->getMessage(), 'fields' => (object) $e->errors]], 422);
        }
        View::setFormState($e->errors, $e->input);
        return $this->back($request, '/');
    }

    /** A business rule said no. */
    protected function refused(Request $request, string $message): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['error' => ['code' => 'rule', 'message' => $message]], 409);
        }
        return $this->back($request, '/', $message, 'error');
    }

    protected function requireRole(array $roles): array
    {
        Auth::require($roles);
        return Auth::user();
    }

    protected function intInput(Request $request, string $key, int $default = 0): int
    {
        $value = $request->input($key, $default);
        return is_numeric($value) ? (int) $value : $default;
    }

    protected function notFound(string $message = 'Not found'): never
    {
        throw new HttpException(404, $message);
    }

    /** Sends the browser elsewhere from inside a nested call. */
    protected function goTo(string $url, ?string $message = null): never
    {
        throw new RedirectException(str_starts_with($url, '/') ? App::url($url) : $url, $message);
    }
}
