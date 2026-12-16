<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\ValidationException;
use App\Services\NotificationService;
use App\Services\PaymentService;
use App\Services\IntegrationService;

/**
 * Settings screen (P1-SYS-02, LOG-05): cafe name, opening hours, expiry and wait
 * thresholds, session timeouts, sign-up approval and the login-method switches.
 * Every change is audited with old and new values.
 */
final class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/settings', [
            'activeNav' => 'settings',
            'title' => 'Settings',
            'definitions' => (array) Config::get('settings', []),
            'values' => Settings::all(),
            'loginMethods' => Database::fetchAll('SELECT * FROM login_methods ORDER BY sort_order, code'),
            'paymentMethods' => PaymentService::methods(),
            'integrations' => IntegrationService::status(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function update(Request $request): Response
    {
        Auth::require(['admin']);
        $input = $request->all();
        $values = [];
        $errors = [];
        foreach ((array) Config::get('settings', []) as $key => $definition) {
            [$default, $label, $unit, $min, $max] = $definition;
            if ($key === 'opening_hours') {
                $hours = self::openingHours($input, $errors);
                if ($hours !== null) {
                    $values[$key] = $hours;
                }
                continue;
            }
            if (!array_key_exists($key, $input)) {
                if (is_bool($default)) {
                    $values[$key] = false; // unchecked checkbox
                }
                continue;
            }
            $raw = $input[$key];
            if (is_bool($default)) {
                $values[$key] = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_int($default)) {
                if (!is_numeric($raw) || (int) $raw < $min || (int) $raw > $max) {
                    $errors[$key] = $label . ' must be between ' . $min . ' and ' . $max . ($unit !== '' ? ' ' . $unit : '') . '.';
                    continue;
                }
                $values[$key] = (int) $raw;
            } else {
                $text = trim((string) $raw);
                if (mb_strlen($text) < $min || mb_strlen($text) > $max) {
                    $errors[$key] = $label . ' must be ' . $min . ' to ' . $max . ' characters.';
                    continue;
                }
                $values[$key] = $text;
            }
        }
        // Wait bands must make sense together.
        if (isset($values['amber_after_minutes'], $values['red_after_minutes'])
            && $values['red_after_minutes'] <= $values['amber_after_minutes']) {
            $errors['red_after_minutes'] = 'Red after must be later than Amber after.';
        }
        if (isset($values['unpaid_alert_minutes'], $values['unpaid_expiry_minutes'])
            && $values['unpaid_alert_minutes'] >= $values['unpaid_expiry_minutes']) {
            $errors['unpaid_alert_minutes'] = 'The unpaid alert must come before the unpaid expiry, or it can never fire.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        Settings::setMany($values);
        self::updateLoginMethods($input);
        return $this->redirect('/admin/settings', 'Settings saved. Changes apply at once and are in the audit log.');
    }

    /** Payment method on/off switches (P3-GW-02). */
    public function paymentMethods(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $enabled = array_map('strval', (array) $request->input('payment_method', []));
        foreach (PaymentService::methods() as $method) {
            PaymentService::setMethodEnabled($method['code'], in_array($method['code'], $enabled, true), $admin);
        }
        return $this->redirect('/admin/settings', 'Payment methods saved. Switched-off methods disappear from checkout at once.');
    }

    public function manualPayments(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $method = (string) $request->input('method', '');
        $qrKey = null;
        if (($file = $request->file('qr')) !== null) {
            $qrKey = PaymentService::storeProof($file, 'qr');
        }
        PaymentService::saveManualSettings($method, $request->all(), $admin, $qrKey);
        return $this->redirect('/admin/settings', payment_method_label($method) . ' account details saved.');
    }

    /** Opening hours arrive as open_0..open_6 / close_0..close_6 / closed_0..closed_6. */
    private static function openingHours(array $input, array &$errors): ?array
    {
        if (!array_key_exists('open_0', $input)) {
            return null;
        }
        $hours = [];
        for ($day = 0; $day < 7; $day++) {
            if (!empty($input['closed_' . $day])) {
                $hours[] = null;
                continue;
            }
            $open = trim((string) ($input['open_' . $day] ?? ''));
            $close = trim((string) ($input['close_' . $day] ?? ''));
            $valid = fn (string $t) => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
            if (!$valid($open) || !$valid($close) || $close <= $open) {
                $errors['opening_hours'] = 'Opening hours need a valid open and close time, with close after open.';
                return null;
            }
            $hours[] = [$open, $close];
        }
        return $hours;
    }

    /** System-wide login-method switches (LOG-05). Audited per method. */
    private static function updateLoginMethods(array $input): void
    {
        if (!array_key_exists('login_methods_present', $input)) {
            return;
        }
        $enabled = array_map('strval', (array) ($input['login_method'] ?? []));
        foreach (Database::fetchAll('SELECT * FROM login_methods ORDER BY sort_order') as $method) {
            $nowEnabled = in_array($method['code'], $enabled, true);
            if ((bool) $method['is_enabled'] === $nowEnabled) {
                continue;
            }
            Database::transaction(function () use ($method, $nowEnabled): void {
                Database::update('login_methods', ['is_enabled' => $nowEnabled], ['code' => $method['code']]);
                AuditLog::record('login_method_changed', 'login_method', $method['code'],
                    ['is_enabled' => (int) $method['is_enabled']], ['is_enabled' => $nowEnabled]);
            });
        }
    }
}
