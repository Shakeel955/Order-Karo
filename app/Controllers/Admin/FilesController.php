<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Storage\Storage;
use App\Services\Storage\StorageDriver;

/** Admin-only door to private files (receipts, backups). Supabase files open through a 60-second signed link. */
final class FilesController extends Controller
{
    public function show(Request $request): Response
    {
        Auth::require(['admin']);
        $key = (string) $request->query('key', '');
        try {
            Storage::cleanKey($key);
        } catch (\InvalidArgumentException) {
            throw new HttpException(404);
        }
        if (!str_starts_with($key, 'receipts/') && !str_starts_with($key, 'backups/')) {
            throw new HttpException(404);
        }
        $driver = Storage::driver();
        $signed = $driver->url(StorageDriver::PRIVATE, $key, 60);
        if ($signed !== null) {
            return Response::redirect($signed);
        }
        $bytes = $driver->read(StorageDriver::PRIVATE, $key);
        if ($bytes === null) {
            throw new HttpException(404);
        }
        $type = match (strtolower(pathinfo($key, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
        return new Response($bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline; filename="' . basename($key) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
