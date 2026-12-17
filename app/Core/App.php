<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The application kernel: starts the session, finds out who is signed in, handles one
 * request and returns its response. Tests call handle() directly, without a web server.
 */
final class App
{
    public static string $basePath = '';
    private static ?Request $request = null;

    public static function basePath(): string
    {
        return self::$basePath;
    }

    public static function request(): ?Request
    {
        return self::$request;
    }

    /** Link to an app page: url('menu') gives /order-karo/menu. Full URLs are returned unchanged. */
    public static function url(string $path = ''): string
    {
        if ($path !== '' && preg_match('#^(https?:)?//#', $path)) {
            return $path;
        }
        return self::$basePath . '/' . ltrim($path, '/');
    }

    /** Link to a file in public/assets with a version, so browsers pick up changed files. */
    public static function asset(string $path): string
    {
        $path = ltrim($path, '/');
        $file = BASE_PATH . '/public/assets/' . $path;
        return self::$basePath . '/assets/' . $path . '?v=' . (is_file($file) ? filemtime($file) : 1);
    }

    /** Entry point for web requests. */
    public static function run(): void
    {
        self::boot();
        self::handle(Request::fromGlobals())->send();
        // Vercel has no persistent disk for the lock file: there the external scheduler calls /internal/jobs/run.
        if ((string) (getenv('VERCEL') ?: '') === '') {
            JobRunner::tick();
        }
    }

    /** Starts the session and loads the signed-in user. */
    public static function boot(): void
    {
        Config::load();
        Session::start();
        Auth::resume();
        I18n::setLocale((string) (Auth::user()['language'] ?? Session::get('language', 'en')));
    }

    /** Handles one request. Never throws: every failure becomes a response. */
    public static function handle(Request $request): Response
    {
        Csp::reset();
        self::$request = $request;
        self::$basePath = $request->basePath;
        // Presence (COM-07): remember which screen this session is on.
        $user = Auth::user();
        if ($user !== null) {
            $screen = match (true) {
                str_starts_with($request->path, '/counter') || str_starts_with($request->path, '/api/counter') || $request->path === '/tables' => 'counter',
                str_starts_with($request->path, '/kitchen') || str_starts_with($request->path, '/api/kitchen') => 'kitchen',
                str_starts_with($request->path, '/admin') || str_starts_with($request->path, '/api/admin') => 'admin',
                default => $user['role'] === 'customer' ? 'customer' : Session::get('screen'),
            };
            if ($screen !== null) {
                Session::put('screen', $screen);
                Session::describe((int) $user['id'], $screen);
            }
        }
        View::reset();
        View::share('auth', Auth::user());
        View::share('request', $request);

        try {
            $response = (new Router(require BASE_PATH . '/app/routes.php'))->dispatch($request);
        } catch (ValidationException $e) {
            $response = $request->wantsJson()
                ? Response::json(['error' => ['code' => 'validation', 'message' => $e->getMessage(), 'fields' => (object) $e->errors]], 422)
                : self::backWithError($request, $e);
        } catch (RedirectException $e) {
            if ($e->flash !== null) {
                Session::flash('toast', ['type' => 'info', 'message' => $e->flash]);
            }
            $response = Response::redirect($e->url);
        } catch (HttpException $e) {
            $response = self::error($request, $e);
        } catch (\Throwable $e) {
            Logger::exception($e);
            $response = self::error($request, new HttpException(
                500,
                Env::bool('APP_DEBUG') ? get_class($e) . ': ' . $e->getMessage() : 'Something went wrong on our side. Please try again.'
            ));
        }

        // Shared browser security policy for every response.
        $response = $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self), payment=(self)')
            ->withHeader('Content-Security-Policy', "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; img-src 'self' data: blob:" . self::storageImageHost() . "; font-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'nonce-" . Csp::nonce() . "'; connect-src 'self'; object-src 'none'");
        if ($request->isSecure()) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        return $response;
    }

    /** 401 sends visitors to sign-in, 419 sends them back, the rest show an error page. */
    private static function error(Request $request, HttpException $e): Response
    {
        if ($request->wantsJson()) {
            $code = $e->errorCode !== '' ? $e->errorCode : [401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 419 => 'page_expired'][$e->status] ?? 'error';
            return Response::json(['error' => ['code' => $code, 'message' => $e->getMessage()]], $e->status);
        }
        if ($e->status === 401 && Auth::twoFactorPending()) {
            return Response::redirect(self::url('/two-factor'));
        }
        if ($e->status === 401) {
            $next = in_array($request->path, ['/', '/sign-out'], true) ? '' : '?next=' . rawurlencode($request->path);
            return Response::redirect(self::url('/sign-in') . $next);
        }
        if ($e->status === 419) {
            return self::backWithError($request, $e);
        }
        return Response::html(View::render('errors/error', ['status' => $e->status, 'message' => $e->getMessage()], null), $e->status);
    }

    /** Menu photos live on Supabase Storage in production: allow that one host to load images. */
    private static function storageImageHost(): string
    {
        if (strtolower((string) Env::get('STORAGE_DRIVER', 'local')) !== 'supabase') {
            return '';
        }
        $parts = parse_url(trim((string) Env::get('SUPABASE_URL', '')));
        return isset($parts['scheme'], $parts['host']) && $parts['scheme'] === 'https' ? ' https://' . $parts['host'] : '';
    }

    private static function backWithError(Request $request, \RuntimeException $e): Response
    {
        Session::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        if ($e instanceof ValidationException) {
            View::setFormState($e->errors, $e->input);
        }
        $referer = (string) $request->header('Referer');
        $path = (string) parse_url($referer, PHP_URL_PATH);
        $target = $path !== '' && (self::$basePath === '' || $path === self::$basePath || str_starts_with($path, self::$basePath . '/')) ? $path . (($query = parse_url($referer, PHP_URL_QUERY)) ? '?' . $query : '') : self::url('/');
        return Response::redirect($target);
    }
}
