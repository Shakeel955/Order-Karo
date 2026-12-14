<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Checks input against small rule strings and returns one message per wrong field.
 *
 *   Validator::check($input, ['full_name' => 'required|string|max:100'])
 *
 * Rules: required, nullable, string, integer, number, boolean, array, min:n, max:n,
 * in:a,b,c, phone, same:field, different:field, date, time, digits:n, file, max_kb:n, mimes:jpg,png
 */
final class Validator
{
    /** Returns field => message. Empty when everything is valid. */
    public static function check(array $data, array $rules, array $labels = []): array
    {
        $errors = [];
        foreach ($rules as $field => $ruleString) {
            $ruleList = explode('|', (string) $ruleString);
            $value = $data[$field] ?? null;
            if (in_array('nullable', $ruleList, true) && self::blank($value)) {
                continue;
            }
            $numeric = in_array('number', $ruleList, true) || in_array('integer', $ruleList, true);
            foreach ($ruleList as $rule) {
                [$name, $parameter] = array_pad(explode(':', $rule, 2), 2, null);
                if ($name === 'nullable' || ($name !== 'required' && self::blank($value))) {
                    continue;
                }
                $message = self::test((string) $name, $parameter, $value, $data, $numeric);
                if ($message !== null) {
                    $other = $parameter === null ? '' : ($labels[$parameter] ?? self::label($parameter));
                    $errors[$field] = strtr($message, [
                        ':field' => $labels[$field] ?? self::label((string) $field),
                        ':value' => (string) $parameter,
                        ':other' => $other,
                    ]);
                    break;
                }
            }
        }
        return $errors;
    }

    /** Throws ValidationException with the messages when something is wrong. */
    public static function validate(array $data, array $rules, array $labels = []): void
    {
        $errors = self::check($data, $rules, $labels);
        if ($errors !== []) {
            throw new ValidationException($errors, $data);
        }
    }

    public static function blank(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    private static function label(string $field): string
    {
        return ucfirst(str_replace('_', ' ', $field));
    }

    private static function test(string $name, ?string $parameter, mixed $value, array $data, bool $numeric): ?string
    {
        $text = is_string($value) ? trim($value) : $value;
        $size = match (true) {
            is_array($value) => count($value),
            is_int($value), is_float($value) => $value,
            $numeric => is_numeric($text) ? (float) $text : 0.0,
            default => mb_strlen((string) $text),
        };
        $limit = is_array($value) ? $size : ($numeric ? $size : mb_strlen((string) $text));

        return match ($name) {
            'required' => self::blank($value) ? ':field is required.' : null,
            'string' => is_string($value) ? null : ':field must be text.',
            'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $text)) ? null : ':field must be a whole number.',
            'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($text)) ? null : ':field must be a number.',
            'boolean' => in_array($value, [true, false, 1, 0, '1', '0', 'true', 'false', 'on', 'yes', 'no'], true) ? null : ':field must be yes or no.',
            'array' => is_array($value) ? null : ':field must be a list.',
            'min' => $limit < (float) $parameter
                ? (is_array($value) ? ':field needs at least :value entries.' : ($numeric ? ':field must be at least :value.' : ':field must be at least :value characters.'))
                : null,
            'max' => $limit > (float) $parameter
                ? (is_array($value) ? ':field can have at most :value entries.' : ($numeric ? ':field must be at most :value.' : ':field must be at most :value characters.'))
                : null,
            'in' => in_array((string) $text, explode(',', (string) $parameter), true) ? null : ':field has a value that is not allowed.',
            'phone' => Phone::normalize((string) $text) !== null ? null : 'Enter a valid mobile number, for example 0300 1234567.',
            'same' => (string) $text === (string) ($data[$parameter] ?? '') ? null : ':field must match :other.',
            'different' => (string) $text !== (string) ($data[$parameter] ?? '') ? null : ':field must be different from :other.',
            'date' => self::isDate((string) $text) ? null : ':field must be a date.',
            'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $text) ? null : ':field must be a time, for example 08:00.',
            'digits' => preg_match('/^\d{' . (int) $parameter . '}$/', (string) $text) ? null : ':field must be exactly :value digits.',
            'file' => self::isUpload($value) ? null : 'Choose a file to upload.',
            'max_kb' => self::isUpload($value) && (int) $value['size'] <= (int) $parameter * 1024 ? null : 'The file must be ' . rtrim(rtrim(number_format(((int) $parameter) / 1024, 1), '0'), '.') . ' MB or smaller.',
            'mimes' => self::isUpload($value) && self::hasExtension($value, explode(',', (string) $parameter)) ? null : 'The file must be a :value file.',
            default => throw new \InvalidArgumentException("Unknown validation rule: $name"),
        };
    }

    private static function isDate(string $text): bool
    {
        $date = \DateTime::createFromFormat('Y-m-d', $text);
        return $date !== false && $date->format('Y-m-d') === $text;
    }

    private static function isUpload(mixed $value): bool
    {
        return is_array($value)
            && ($value['error'] ?? null) === UPLOAD_ERR_OK
            && is_string($value['tmp_name'] ?? null)
            && is_file($value['tmp_name']);
    }

    private static function hasExtension(array $file, array $allowed): bool
    {
        $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }
        $allowed = array_map(fn ($item) => $item === 'jpeg' ? 'jpg' : strtolower(trim($item)), $allowed);
        return in_array($extension, $allowed, true);
    }
}
