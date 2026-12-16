<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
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
        return self::decode(Database::fetch('SELECT * FROM receipts WHERE id = ?', [$id]));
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
