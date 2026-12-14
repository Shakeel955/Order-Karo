<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Renders PHP templates from app/Views. Templates are plain PHP files; every value they
 * print goes through e().
 */
final class View
{
    private static array $errors = [];
    private static array $old = [];
    private static array $shared = [];

    private const NEVER_REFILL = ['password', 'password_confirmation', 'current_password', 'new_password', '_csrf', 'code'];

    /** Called once per request. Picks up the errors and input of a form that failed validation. */
    public static function reset(): void
    {
        $form = Session::pullFlash('_form');
        self::$errors = is_array($form) ? ($form['errors'] ?? []) : [];
        self::$old = is_array($form) ? ($form['old'] ?? []) : [];
        self::$shared = [];
    }

    public static function share(string $key, mixed $value): void
    {
        self::$shared[$key] = $value;
    }

    /** Remembers failed input and messages for the page the user is sent back to. */
    public static function setFormState(array $errors, array $input): void
    {
        Session::flash('_form', ['errors' => $errors, 'old' => array_diff_key($input, array_flip(self::NEVER_REFILL))]);
    }

    /** What a field held before validation failed, so the form can be refilled. */
    public static function old(string $key, mixed $default = ''): mixed
    {
        $value = self::$old;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public static function error(string $key): ?string
    {
        return self::$errors[$key] ?? null;
    }

    public static function errors(): array
    {
        return self::$errors;
    }

    public static function render(string $template, array $data = [], ?string $layout = 'plain'): string
    {
        $content = self::partial($template, $data);
        if ($layout === null) {
            return $content;
        }
        return self::partial('layouts/' . $layout, ['content' => $content] + $data);
    }

    public static function partial(string $template, array $data = []): string
    {
        $file = BASE_PATH . '/app/Views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("View $template not found");
        }
        extract(self::$shared, EXTR_SKIP);
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require $file;
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }
}
