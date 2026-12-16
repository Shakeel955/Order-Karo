<?php
declare(strict_types=1);

use App\Core\App;
use App\Core\Csrf;
use App\Core\Env;
use App\Core\I18n;
use App\Core\Money;
use App\Core\Settings;
use App\Core\View;

/** Escapes a value for HTML output. Used for every value printed in a template. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Builds a link to an app page. url('menu') gives /order-karo/menu */
function url(string $path = ''): string
{
    return App::url($path);
}

/** Builds a link to a file in public/assets, with a version for cache busting. */
function asset(string $path): string
{
    return App::asset($path);
}

/** Renders a shared template from app/Views/partials without a layout. */
function partial(string $template, array $data = []): string
{
    return View::partial($template, $data);
}

function csrf_field(): string
{
    return Csrf::field();
}

function csrf_token(): string
{
    return Csrf::token();
}

/** Formats an amount stored in paisa: 41400 gives "Rs 414" (BR-01). */
function money(int|float|string|null $paisa): string
{
    return Money::format((int) $paisa);
}

/** Translates an English string. Missing translations fall back to English (P4-I18N-02). */
function __(string $text, array $replace = []): string
{
    return I18n::get($text, $replace);
}

/** Inline icon from the project icon set. Decorative: always paired with visible text. */
function icon(string $name, string $class = 'icon'): string
{
    return sprintf(
        '<svg class="%s" aria-hidden="true" focusable="false"><use href="%s#%s"></use></svg>',
        e($class),
        e(asset('img/icons.svg')),
        e($name)
    );
}

function config(string $key, mixed $default = null): mixed
{
    return App\Core\Config::get($key, $default);
}

function setting(string $key): mixed
{
    return Settings::get($key);
}

/** The value a field had before validation failed, so the form can be refilled. */
function old(string $key, mixed $default = ''): string
{
    return e(View::old($key, $default));
}

/** The validation message for a field, or an empty string. */
function error(string $key): string
{
    $message = View::error($key);
    return $message === null ? '' : '<p class="field-error" id="' . e($key) . '-error" role="alert">' . icon('alert-circle') . ' ' . e($message) . '</p>';
}

/** class="invalid" when a field failed validation. */
function invalid(string $key): string
{
    return View::error($key) === null ? '' : ' invalid';
}

function selected(bool $condition): string
{
    return $condition ? ' selected' : '';
}

function checked(bool $condition): string
{
    return $condition ? ' checked' : '';
}

/** Current time in UTC as stored in the database. */
function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

/** Random version 4 UUID, used for public ids in links (never sequential). */
function uuid4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/** Random token for links and references. */
function random_token(int $bytes = 20): string
{
    return bin2hex(random_bytes($bytes));
}

/** Human label for an order status (status is never shown by colour alone, NFR-10). */
function status_label(?string $status): string
{
    return [
        'placed' => 'Placed',
        'awaiting_payment' => 'Awaiting payment',
        'confirmed' => 'Confirmed',
        'preparing' => 'Preparing',
        'ready' => 'Ready',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'refunded' => 'Refunded',
        'pending' => 'Pending',
        'scheduled' => 'Scheduled',
        'pending_verification' => 'Pending verification',
        'submitted' => 'Waiting for the counter',
        'partly_received' => 'Partly received',
        'received' => 'Received',
        'draft' => 'Draft',
        'sent' => 'Sent',
        'open' => 'Open',
        'closed' => 'Closed',
        'force_closed' => 'Force closed',
        'waiting' => 'Waiting',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'new' => 'New',
        'reviewed' => 'Reviewed',
        'dismissed' => 'Dismissed',
        'paid' => 'Paid',
        'failed' => 'Failed',
    ][$status ?? ''] ?? ucfirst(str_replace('_', ' ', (string) $status));
}

/** Status badge with icon and text. */
function status_badge(?string $status): string
{
    [$class, $iconName] = match ($status) {
        'ready', 'completed', 'paid', 'received', 'approved', 'reviewed' => ['badge--olive', 'check-circle'],
        'awaiting_payment', 'placed', 'pending', 'scheduled', 'pending_verification', 'submitted', 'waiting', 'new', 'draft', 'open' => ['badge--slate', 'clock'],
        'confirmed', 'preparing' => ['badge--coffee', 'flame'],
        'cancelled', 'failed', 'refunded', 'rejected', 'dismissed' => ['badge--terracotta', 'alert-circle'],
        default => ['badge--outline', 'receipt'],
    };
    return '<span class="badge ' . $class . '">' . icon($iconName) . ' ' . e(status_label($status)) . '</span>';
}

function payment_method_label(?string $method): string
{
    return [
        'card' => 'Card (online)',
        'cash' => 'Cash at counter',
        'bank_transfer' => 'Bank transfer',
        'jazzcash' => 'JazzCash',
        'easypaisa' => 'Easypaisa',
        'wallet' => 'Wallet',
    ][$method ?? ''] ?? ucfirst(str_replace('_', ' ', (string) $method));
}

function channel_label(?string $channel): string
{
    return ['app' => 'Customer app', 'counter' => 'Counter', 'table' => 'Table'][$channel ?? '']
        ?? ucfirst(str_replace('_', ' ', (string) $channel));
}

/** URL of an uploaded menu image, or null when the item has none. */
function image_url(?string $path): ?string
{
    if ($path === null || $path === '') {
        return null;
    }
    if (str_starts_with($path, 'assets/')) {
        return url('/' . ltrim($path, '/'));
    }
    if (strtolower((string) \App\Core\Env::get('STORAGE_DRIVER', 'local')) === 'supabase') {
        return \App\Services\Storage\Storage::publicUrl(basename($path));
    }
    $uploadUrl = rtrim((string) \App\Core\Env::get('UPLOAD_URL', '/uploads'), '/');
    if (preg_match('#^https?://#', $uploadUrl)) {
        return $uploadUrl . '/' . ltrim($path, '/');
    }
    return url('/' . ltrim($uploadUrl . '/' . ltrim($path, '/'), '/'));
}

/** "5 min ago" style age for a stored UTC time. */
function ago(?string $utc): string
{
    if (!$utc) {
        return '';
    }
    $seconds = max(0, time() - strtotime($utc . ' UTC'));
    if ($seconds < 60) {
        return 'just now';
    }
    $minutes = intdiv($seconds, 60);
    if ($minutes < 60) {
        return $minutes . ' min ago';
    }
    $hours = intdiv($minutes, 60);
    return $hours < 24 ? $hours . ' h ago' : intdiv($hours, 24) . ' d ago';
}

/** Per-request nonce that lets our own inline <script> blocks run under the Content-Security-Policy. */
function csp_nonce(): string
{
    return \App\Core\Csp::nonce();
}
