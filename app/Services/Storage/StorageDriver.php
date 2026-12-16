<?php
declare(strict_types=1);

namespace App\Services\Storage;

/**
 * Where uploaded files live. Two visibilities:
 *  - public:  menu photos, anyone with the link can view (url() never expires)
 *  - private: backups, receipts, payment proofs; only reachable through an admin-checked route
 * Keys look like "menu/item-ab12.jpg" (letters, digits, / _ . - only).
 */
interface StorageDriver
{
    public const PUBLIC = 'public';
    public const PRIVATE = 'private';

    public function put(string $visibility, string $key, string $localFile, string $contentType): void;

    public function delete(string $visibility, string $key): void;

    /** Raw bytes, or null when the file does not exist. */
    public function read(string $visibility, string $key): ?string;

    /** Link for browsers. Public: permanent. Private: short-lived signed link (or null if the driver cannot sign). */
    public function url(string $visibility, string $key, int $ttlSeconds = 60): ?string;

    /** @return list<array{key:string,size:int,modified:int}> files under a prefix, for retention. */
    public function list(string $visibility, string $prefix): array;
}
