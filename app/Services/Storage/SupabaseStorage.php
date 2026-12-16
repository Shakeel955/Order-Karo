<?php
declare(strict_types=1);

namespace App\Services\Storage;

use App\Core\Env;

/**
 * Supabase Storage over its REST API (free plan, no card). Uses the server-side service key,
 * which must stay in Vercel environment variables and never reach the browser.
 */
final class SupabaseStorage implements StorageDriver
{
    /** @param null|callable(string,string,array,?string):array{0:int,1:string} $transport test hook: (method, url, headers, body) => [status, body] */
    public function __construct(private $transport = null)
    {
    }

    public static function configured(): bool
    {
        return trim((string) Env::get('SUPABASE_URL', '')) !== '' && trim((string) Env::get('SUPABASE_SERVICE_KEY', '')) !== '';
    }

    public function put(string $visibility, string $key, string $localFile, string $contentType): void
    {
        $body = (string) file_get_contents($localFile);
        [$status, $response] = $this->call('POST', $this->objectUrl($visibility, $key), [
            'Content-Type: ' . $contentType, 'x-upsert: true',
        ], $body);
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('Storage upload failed (HTTP ' . $status . '): ' . substr($response, 0, 160));
        }
        @unlink($localFile);
    }

    public function delete(string $visibility, string $key): void
    {
        $this->call('DELETE', $this->objectUrl($visibility, $key), [], null);
    }

    public function read(string $visibility, string $key): ?string
    {
        $url = $this->base() . '/storage/v1/object/authenticated/' . $this->bucket($visibility) . '/' . Storage::cleanKey($key);
        [$status, $response] = $this->call('GET', $url, [], null);
        return $status === 200 ? $response : null;
    }

    public function url(string $visibility, string $key, int $ttlSeconds = 60): ?string
    {
        $key = Storage::cleanKey($key);
        if ($visibility === self::PUBLIC) {
            return $this->base() . '/storage/v1/object/public/' . $this->bucket($visibility) . '/' . $key;
        }
        [$status, $response] = $this->call('POST', $this->base() . '/storage/v1/object/sign/' . $this->bucket($visibility) . '/' . $key,
            ['Content-Type: application/json'], json_encode(['expiresIn' => max(10, $ttlSeconds)]));
        $signed = $status === 200 ? (json_decode($response, true)['signedURL'] ?? null) : null;
        if (!is_string($signed)) {
            return null;
        }
        return $this->base() . '/storage/v1' . (str_starts_with($signed, '/') ? '' : '/') . $signed;
    }

    public function list(string $visibility, string $prefix): array
    {
        [$status, $response] = $this->call('POST', $this->base() . '/storage/v1/object/list/' . $this->bucket($visibility),
            ['Content-Type: application/json'], json_encode(['prefix' => trim($prefix, '/'), 'limit' => 1000, 'sortBy' => ['column' => 'created_at', 'order' => 'asc']]));
        $out = [];
        foreach (($status === 200 ? json_decode($response, true) : null) ?: [] as $row) {
            if (!is_array($row) || empty($row['name']) || ($row['id'] ?? null) === null) {
                continue; // folders have no id
            }
            $out[] = [
                'key' => trim($prefix, '/') . '/' . $row['name'],
                'size' => (int) ($row['metadata']['size'] ?? 0),
                'modified' => (int) strtotime((string) ($row['created_at'] ?? 'now')),
            ];
        }
        return $out;
    }

    private function base(): string
    {
        return rtrim(trim((string) Env::get('SUPABASE_URL', '')), '/');
    }

    private function bucket(string $visibility): string
    {
        return $visibility === self::PUBLIC
            ? (trim((string) Env::get('SUPABASE_PUBLIC_BUCKET', '')) ?: 'public-files')
            : (trim((string) Env::get('SUPABASE_PRIVATE_BUCKET', '')) ?: 'private-files');
    }

    private function objectUrl(string $visibility, string $key): string
    {
        return $this->base() . '/storage/v1/object/' . $this->bucket($visibility) . '/' . Storage::cleanKey($key);
    }

    /** @return array{0:int,1:string} */
    private function call(string $method, string $url, array $headers, ?string $body): array
    {
        $key = trim((string) Env::get('SUPABASE_SERVICE_KEY', ''));
        // New-style keys (sb_secret_...) are not JWTs: send them only in apikey. Legacy service_role JWTs also go in Authorization.
        $auth = str_starts_with($key, 'sb_') ? ['apikey: ' . $key] : ['Authorization: Bearer ' . $key, 'apikey: ' . $key];
        $headers = array_merge($auth, $headers);
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8, // Vercel Hobby allows about 10 s per request
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            throw new \RuntimeException('Storage connection error: ' . $error);
        }
        return [$status, (string) $response];
    }
}
