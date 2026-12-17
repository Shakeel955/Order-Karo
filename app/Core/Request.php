<?php
declare(strict_types=1);

namespace App\Core;

/**
 * One incoming HTTP request. The path is relative to the folder the app is served from,
 * so routes are written the same way whether the app runs at / or at /order-karo.
 */
final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $basePath,
        public readonly array $query,
        public readonly array $post,
        public readonly array $files,
        public readonly array $server,
        public readonly array $cookies,
        private readonly ?array $json = null,
    ) {
    }

    public static function fromGlobals(): self
    {
        $server = $_SERVER;
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $path = parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = is_string($path) ? rawurldecode($path) : '/';

        // SCRIPT_NAME is /order-karo/index.php when Apache serves the app from a subfolder.
        // Vercel can expose a nested request path as SCRIPT_NAME, so an explicit
        // APP_BASE_PATH must win when it is configured.
        $scriptDir = str_replace('\\', '/', dirname((string) ($server['SCRIPT_NAME'] ?? '/index.php')));
        $configuredBasePath = Env::get('APP_BASE_PATH');
        $basePath = $configuredBasePath !== null
            ? rtrim($configuredBasePath, '/')
            : (in_array($scriptDir, ['/', '.', '\\'], true) ? '' : rtrim($scriptDir, '/'));
        if ($basePath !== '' && str_starts_with(strtolower($path), strtolower($basePath))) {
            $path = substr($path, strlen($basePath));
        }
        $path = '/' . trim($path, '/');

        // HTML forms can only send GET and POST. A hidden _method field adds PUT, PATCH and DELETE.
        if ($method === 'POST' && isset($_POST['_method'])) {
            $override = strtoupper((string) $_POST['_method']);
            if (in_array($override, ['PUT', 'PATCH', 'DELETE'], true)) {
                $method = $override;
            }
        }

        $json = null;
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            $contentType = (string) ($server['CONTENT_TYPE'] ?? $server['HTTP_CONTENT_TYPE'] ?? '');
            $raw = $_POST === [] || str_contains($contentType, 'json') ? (string) file_get_contents('php://input') : '';
            if (trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                $json = is_array($decoded) ? $decoded : null;
            }
        }

        return new self($method, $path, $basePath, $_GET, $_POST, $_FILES, $server, $_COOKIE, $json);
    }

    /** A value from the JSON body, then the form, then the query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->json[$key] ?? $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function all(): array
    {
        return array_merge($this->query, $this->post, $this->json ?? []);
    }

    public function only(array $keys): array
    {
        $all = $this->all();
        return array_intersect_key($all, array_flip($keys));
    }

    /** An uploaded file, or null when none was chosen. */
    public function file(string $key): ?array
    {
        $file = $this->files[$key] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $file;
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->server[$key] ?? null;
        return $value === null ? null : (string) $value;
    }

    public function ip(): string
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '127.0.0.1');
        // Behind Vercel the socket address is the platform proxy, so every visitor would share
        // one rate-limit bucket. Vercel overwrites these headers, so they cannot be spoofed there.
        // Elsewhere (XAMPP, plain Apache) the headers are client-controlled and are ignored.
        if (!self::behindTrustedProxy($this->server)) {
            return $remote;
        }
        foreach (['HTTP_X_VERCEL_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $key) {
            $value = trim(explode(',', (string) ($this->server[$key] ?? ''))[0]);
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_IP) !== false) {
                return $value;
            }
        }
        return $remote;
    }

    /** True only on Vercel, or when TRUST_PROXY_HEADERS=true is set explicitly. */
    public static function behindTrustedProxy(array $server): bool
    {
        return (string) \App\Core\Env::get('TRUST_PROXY_HEADERS', '') === 'true'
            || (isset($server['HTTP_X_VERCEL_ID']) && (string) (getenv('VERCEL') ?: '') !== '');
    }

    public function userAgent(): string
    {
        return substr((string) ($this->server['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public function isApi(): bool
    {
        return str_starts_with($this->path, '/api/');
    }

    /** True when the caller is JavaScript and expects JSON back. */
    public function wantsJson(): bool
    {
        if (str_contains((string) $this->header('Accept'), 'application/json') || $this->header('X-Requested-With') === 'fetch') {
            return true;
        }
        // A plain browser form posted to an /api/ path (kitchen Start, counter Complete...) asks for a page, not JSON.
        // Scripts and tools send no Accept header or JSON, so they keep getting JSON.
        return $this->isApi() && !str_contains((string) $this->header('Accept'), 'text/html');
    }

    public function isSecure(): bool
    {
        $https = (string) ($this->server['HTTPS'] ?? '');
        $forwardedProto = strtolower(trim((string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '')));
        return ($https !== '' && $https !== 'off')
            || (string) ($this->server['SERVER_PORT'] ?? '') === '443'
            || str_starts_with($forwardedProto, 'https')
            || Env::get('APP_ENV', 'development') === 'production';
    }
}
