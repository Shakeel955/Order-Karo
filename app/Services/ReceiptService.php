<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Settings;

/**
 * Receipts (P2-RCP-01 to 03). Generated when an order becomes Confirmed and
 * snapshotted, so opening it again gives an identical receipt whose total
 * equals the order total. Receipts stay in English (P4-I18N-04).
 */
final class ReceiptService
{
    public static function generate(array $order): array
    {
        $existing = Database::fetch('SELECT * FROM receipts WHERE order_id = ?', [(int) $order['id']]);
        if ($existing !== null) {
            return self::decode($existing);
        }
        $detail = OrderService::detail($order);
        $paid = PaymentService::paidPayment((int) $order['id']);
        $snapshot = [
            'cafe_name' => (string) Settings::get('cafe_name'),
            'order_number' => $order['number'],
            'order_public_id' => $order['public_id'],
            'date_time' => Clock::format($order['confirmed_at'] ?? $order['placed_at']),
            'placed_at' => Clock::format($order['placed_at']),
            'customer_name' => $order['customer_name'],
            'table_number' => $order['table_number'],
            'channel' => channel_label($order['channel']),
            'is_preorder' => (int) ($order['is_preorder'] ?? 0) === 1,
            'scheduled_for' => !empty($order['scheduled_for']) ? Clock::format($order['scheduled_for']) : null,
            'items' => array_map(static fn (array $item): array => [
                'name' => $item['name'],
                'quantity' => (int) $item['quantity'],
                'unit_price_paisa' => (int) $item['unit_price_paisa'],
                'options_paisa' => (int) $item['options_paisa'],
                'line_total_paisa' => (int) $item['line_total_paisa'],
                'options' => array_map(static fn (array $o): array => [
                    'group_name' => $o['group_name'],
                    'option_name' => $o['option_name'],
                    'price_add_on_paisa' => (int) $o['price_add_on_paisa'],
                ], $item['options']),
                'combo_components' => $item['combo_snapshot']
                    ? json_decode((string) $item['combo_snapshot'], true) : null,
            ], $detail['items']),
            'subtotal_paisa' => (int) $order['subtotal_paisa'],
            'happy_hour_discount_paisa' => (int) ($order['happy_hour_discount_paisa'] ?? 0),
            'account_discount_paisa' => (int) ($order['account_discount_paisa'] ?? 0),
            'promo_discount_paisa' => (int) ($order['promo_discount_paisa'] ?? 0),
            'loyalty_discount_paisa' => (int) ($order['loyalty_discount_paisa'] ?? 0),
            'discount_paisa' => (int) $order['discount_paisa'],
            'tax_paisa' => (int) $order['tax_paisa'],
            'tax_rate_bp' => (int) ($order['tax_rate_bp'] ?? 0),
            'prices_include_tax' => (int) ($order['prices_include_tax'] ?? 0) === 1,
            'total_paisa' => (int) $order['total_paisa'],
            'payment_method' => $paid['method'] ?? $order['payment_method'],
            'payment_method_label' => payment_method_label($paid['method'] ?? $order['payment_method']),
            'received_by' => $paid['confirmed_by_name'] ?? null,
            'gateway_reference' => $paid['gateway_reference'] ?? ($paid['txn_id'] ?? null),
            'amount_received_paisa' => $paid['amount_received_paisa'] ?? null,
            'change_due_paisa' => $paid['change_due_paisa'] ?? null,
            'business_address' => (string) Settings::get('business_address'),
            'ntn' => (string) Settings::get('business_ntn'),
            'strn' => (string) Settings::get('business_strn'),
            'footer' => (string) Settings::get('receipt_footer'),
        ];
        $number = 'RCP-' . $order['number'] . '-' . gmdate('Ymd', strtotime((string) $order['placed_at'] . ' UTC'));
        try {
            $id = Database::insert('receipts', [
                'order_id' => (int) $order['id'],
                'number' => $number,
                'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => now_utc(),
            ]);
        } catch (\PDOException) {
            $existing = Database::fetch('SELECT * FROM receipts WHERE order_id = ?', [(int) $order['id']]);
            if ($existing !== null) {
                return self::decode($existing);
            }
            throw new \RuntimeException('Receipt could not be generated.');
        }
        $receipt = self::decode(Database::fetch('SELECT * FROM receipts WHERE id = ?', [$id]));
        self::emailToCustomer($order, $receipt); // first generation only, so it is sent once
        return $receipt;
    }

    /** Emails the receipt to the customer's own email address. Never blocks or fails an order. */
    public static function emailToCustomer(array $order, array $receipt): bool
    {
        try {
            $userId = (int) ($order['customer_user_id'] ?? 0);
            $user = $userId > 0 ? Database::fetch('SELECT email, full_name FROM users WHERE id = ?', [$userId]) : null;
            $email = trim((string) ($user['email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return false;
            }
            $d = $receipt['data'];
            $subject = 'Your Order Karo receipt ' . $receipt['number'] . ' · ' . money($d['total_paisa']);
            $result = EmailProvider::send($email, $subject, self::emailText($receipt), self::emailHtml($receipt));
            return $result['status'] === 'sent';
        } catch (\Throwable $e) {
            Logger::error('Receipt email failed: ' . substr($e->getMessage(), 0, 200));
            return false;
        }
    }

    public static function emailText(array $receipt): string
    {
        $d = $receipt['data'];
        $lines = [(string) ($d['cafe_name'] ?? 'Order Karo'), 'Receipt ' . $receipt['number'] . ' · Order ' . $d['order_number'], (string) $d['date_time'], ''];
        foreach ($d['items'] as $i) {
            $lines[] = $i['quantity'] . ' x ' . $i['name'] . '  ' . money($i['line_total_paisa']);
        }
        $lines[] = '';
        $lines[] = 'Total: ' . money($d['total_paisa']) . ' (' . ($d['payment_method_label'] ?? '') . ')';
        if (!empty($d['footer'])) {
            $lines[] = (string) $d['footer'];
        }
        return implode("\n", $lines);
    }

    /** Email-safe HTML (inline styles only: email apps ignore stylesheets). */
    public static function emailHtml(array $receipt): string
    {
        $d = $receipt['data'];
        $h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($d['items'] as $i) {
            $opts = '';
            foreach ($i['options'] ?? [] as $o) {
                $opts .= '<br><span style="color:#777;font-size:12px">' . $h($o['group_name'] . ': ' . $o['option_name']) . '</span>';
            }
            $rows .= '<tr><td style="padding:6px 0;vertical-align:top">' . $h($i['quantity']) . ' × ' . $h($i['name']) . $opts . '</td><td style="padding:6px 0;text-align:right;vertical-align:top">' . $h(money($i['line_total_paisa'])) . '</td></tr>';
        }
        $extra = '';
        foreach ([['Happy hour discount', 'happy_hour_discount_paisa'], ['Account discount', 'account_discount_paisa'], ['Promo discount', 'promo_discount_paisa'], ['Loyalty discount', 'loyalty_discount_paisa']] as [$label, $key]) {
            if ((int) ($d[$key] ?? 0) > 0) {
                $extra .= '<tr><td style="padding:3px 0;color:#555">' . $h($label) . '</td><td style="padding:3px 0;text-align:right;color:#555">−' . $h(money($d[$key])) . '</td></tr>';
            }
        }
        if ((int) ($d['tax_paisa'] ?? 0) !== 0) {
            $extra .= '<tr><td style="padding:3px 0;color:#555">Tax</td><td style="padding:3px 0;text-align:right;color:#555">' . $h(money($d['tax_paisa'])) . '</td></tr>';
        }
        $served = !empty($d['table_number']) ? 'Table ' . $d['table_number'] : 'Counter pickup';
        return '<!doctype html><html><body style="margin:0;background:#f6f1ea;font-family:Arial,Helvetica,sans-serif;color:#222">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="440" cellpadding="0" cellspacing="0" style="max-width:100%;background:#ffffff;border-radius:16px;padding:24px">'
            . '<tr><td align="center" style="padding-bottom:12px;border-bottom:2px dashed #ddd">'
            . '<div style="font-size:18px;font-weight:700">' . $h($d['cafe_name'] ?? 'Order Karo') . '</div>'
            . '<div style="color:#4a5d1f;font-weight:600;margin-top:8px">✔ Paid · ' . $h($d['payment_method_label'] ?? '') . '</div>'
            . '<div style="font-size:32px;font-weight:800;margin:4px 0">' . $h(money($d['total_paisa'])) . '</div>'
            . '<div style="color:#777;font-size:13px">' . $h($d['date_time']) . '</div></td></tr>'
            . '<tr><td style="padding-top:14px;font-size:14px;color:#555">Receipt ' . $h($receipt['number']) . '<br>Order ' . $h($d['order_number']) . ' · ' . $h($served) . '</td></tr>'
            . '<tr><td style="padding-top:10px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border-top:1px solid #eee;border-bottom:1px solid #eee">' . $rows . '</table></td></tr>'
            . '<tr><td style="padding-top:10px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px">'
            . '<tr><td style="padding:3px 0;color:#555">Subtotal</td><td style="padding:3px 0;text-align:right;color:#555">' . $h(money($d['subtotal_paisa'])) . '</td></tr>' . $extra
            . '<tr><td style="padding:8px 0 0;font-weight:700;font-size:16px">Total</td><td style="padding:8px 0 0;text-align:right;font-weight:700;font-size:16px">' . $h(money($d['total_paisa'])) . '</td></tr></table></td></tr>'
            . '<tr><td align="center" style="padding-top:18px;color:#777;font-size:12px">' . $h($d['footer'] ?? 'Thank you for ordering.') . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    public static function forOrder(array $order): ?array
    {
        $row = Database::fetch('SELECT * FROM receipts WHERE order_id = ?', [(int) $order['id']]);
        return $row === null ? null : self::decode($row);
    }

    private static function decode(array $row): array
    {
        $row['data'] = json_decode((string) $row['snapshot'], true) ?: [];
        return $row;
    }
}
