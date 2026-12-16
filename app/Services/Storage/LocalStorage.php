<?php
declare(strict_types=1);

namespace App\Services\Storage;

use App\Core\Config;

/** Files on this machine's disk. For XAMPP and local development only; Vercel has no persistent disk. */
final class LocalStorage implements StorageDriver
{
    public function put(string $visibility, string $key, string $localFile, string $contentType): void
    {
        $path = $this->path($visibility, $key);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('Storage folder could not be created.');
        }
        if (!@rename($localFile, $path) && !@copy($localFile, $path)) {
            throw new \RuntimeException('The file could not be saved. Check the folder permissions.');
        }
    }

    public function delete(string $visibility, string $key): void
    {
        @unlink($this->path($visibility, $key));
    }

    public function read(string $visibility, string $key): ?string
    {
        $path = $this->path($visibility, $key);
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    public function url(string $visibility, string $key, int $ttlSeconds = 60): ?string
    {
        return $visibility === self::PUBLIC ? upload_url($key) : null;
    }

    public function list(string $visibility, string $prefix): array
    {
        $out = [];
        $root = $this->root($visibility);
        foreach (glob($root . '/' . trim($prefix, '/') . '/*') ?: [] as $file) {
            if (is_file($file)) {
                $out[] = ['key' => trim($prefix, '/') . '/' . basename($file), 'size' => (int) filesize($file), 'modified' => (int) filemtime($file)];
            }
        }
        return $out;
    }

    private function root(string $visibility): string
    {
        return $visibility === self::PUBLIC
            ? (string) Config::get('uploads.dir')
            : BASE_PATH . '/storage/private';
    }

    private function path(string $visibility, string $key): string
    {
        return $this->root($visibility) . '/' . Storage::cleanKey($key);
    }
}
