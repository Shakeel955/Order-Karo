<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Services\MenuService;
use App\Services\NotificationService;
use App\Services\PromoService;

/** Combos, promo codes and happy hours (P4-PRM). Money typed in rupees becomes paisa here. */
final class PromotionsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/promotions/index', [
            'activeNav' => 'promotions',
            'title' => 'Promotions',
            'combos' => PromoService::combos(true),
            'promos' => PromoService::promos(true),
            'happyHours' => PromoService::happyHours(true),
            'report' => PromoService::report(),
            'menuItems' => MenuService::itemsForAdmin(null, true),
            'categories' => MenuService::categories(true),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    // ---------- Combos ----------

    public function storeCombo(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        PromoService::saveCombo($this->comboInput($request), $this->comboComponents($request), null, $admin);
        return $this->redirect('/admin/promotions', 'The combo was added.');
    }

    public function updateCombo(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        PromoService::saveCombo($this->comboInput($request), $this->comboComponents($request), (int) $id, $admin);
        return $this->redirect('/admin/promotions', 'The combo was saved.');
    }

    public function comboActive(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $active = $this->activeInput($request, PromoService::combos(true), (int) $id);
        PromoService::setComboActive((int) $id, $active, $admin);
        return $this->redirect('/admin/promotions', $active ? 'The combo is on sale again.' : 'The combo was deactivated.');
    }

    private function comboInput(Request $request): array
    {
        return [
            'name' => (string) $request->input('name', ''),
            'name_ur' => (string) $request->input('name_ur', ''),
            'description' => (string) $request->input('description', ''),
            'description_ur' => (string) $request->input('description_ur', ''),
            'price_paisa' => Money::toPaisa((string) $request->input('price', '0')),
            'sort_order' => (int) $request->input('sort_order', 0),
            'is_active' => $request->input('is_active', 1),
        ];
    }

    /** Fixed items (checkbox + quantity) and category choices (checkbox + choice count). */
    private function comboComponents(Request $request): array
    {
        $components = [];
        $quantities = (array) $request->input('item_quantity', []);
        foreach ((array) $request->input('item_ids', []) as $itemId) {
            $components[] = [
                'menu_item_id' => (int) $itemId,
                'quantity' => max(1, (int) ($quantities[(int) $itemId] ?? $quantities[(string) $itemId] ?? 1)),
            ];
        }
        $choices = (array) $request->input('category_choice_count', []);
        foreach ((array) $request->input('category_ids', []) as $categoryId) {
            $components[] = [
                'category_id' => (int) $categoryId,
                'choice_count' => max(1, (int) ($choices[(int) $categoryId] ?? $choices[(string) $categoryId] ?? 1)),
            ];
        }
        return $components;
    }

    // ---------- Promo codes ----------

    public function storePromo(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        PromoService::savePromo($this->promoInput($request), null, $admin);
        return $this->redirect('/admin/promotions', 'The promo code was added.');
    }

    public function updatePromo(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        PromoService::savePromo($this->promoInput($request), (int) $id, $admin);
        return $this->redirect('/admin/promotions', 'The promo code was saved.');
    }

    public function promoActive(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $active = $this->activeInput($request, PromoService::promos(true), (int) $id);
        PromoService::setPromoActive((int) $id, $active, $admin);
        return $this->redirect('/admin/promotions', $active ? 'The promo code is active again.' : 'The promo code was deactivated.');
    }

    private function promoInput(Request $request): array
    {
        $kind = (string) $request->input('kind', 'percent');
        return [
            'code' => (string) $request->input('code', ''),
            'kind' => $kind,
            // Percentage stays a plain percent; a fixed discount is typed in rupees.
            'value' => $kind === 'fixed'
                ? Money::toPaisa((string) $request->input('value', '0'))
                : (int) $request->input('value', 0),
            'starts_at' => trim((string) $request->input('starts_at', '')) ?: null,
            'ends_at' => trim((string) $request->input('ends_at', '')) ?: null,
            'total_use_limit' => $request->input('total_use_limit'),
            'per_customer_limit' => $request->input('per_customer_limit'),
            'minimum_order_paisa' => Money::toPaisa((string) $request->input('minimum_order', '0')),
            'menu_item_id' => $request->input('menu_item_id'),
            'category_id' => $request->input('category_id'),
            'combine_with_account_discount' => $request->input('combine_with_account_discount'),
            'combine_with_happy_hour' => $request->input('combine_with_happy_hour'),
            'is_active' => $request->input('is_active', 1),
        ];
    }

    // ---------- Happy hours ----------

    public function storeHappyHour(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        PromoService::saveHappyHour($this->happyHourInput($request), null, $admin);
        return $this->redirect('/admin/promotions', 'The happy hour was added.');
    }

    public function updateHappyHour(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        PromoService::saveHappyHour($this->happyHourInput($request), (int) $id, $admin);
        return $this->redirect('/admin/promotions', 'The happy hour was saved.');
    }

    public function happyHourActive(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $active = $this->activeInput($request, PromoService::happyHours(true), (int) $id);
        PromoService::setHappyHourActive((int) $id, $active, $admin);
        return $this->redirect('/admin/promotions', $active ? 'The happy hour is active again.' : 'The happy hour was deactivated.');
    }

    private function happyHourInput(Request $request): array
    {
        return [
            'name' => (string) $request->input('name', ''),
            'discount_pct' => (int) $request->input('discount_pct', 0),
            'days' => (array) $request->input('days', []),
            'start_time' => (string) $request->input('start_time', ''),
            'end_time' => (string) $request->input('end_time', ''),
            'menu_item_id' => $request->input('menu_item_id'),
            'category_id' => $request->input('category_id'),
            'is_active' => $request->input('is_active', 1),
        ];
    }

    private function activeInput(Request $request, array $rows, int $id): bool
    {
        if ($request->input('is_active') !== null) {
            return filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN);
        }
        foreach ($rows as $row) {
            if ((int) $row['id'] === $id) {
                return !(int) $row['is_active'];
            }
        }
        return true;
    }
}
