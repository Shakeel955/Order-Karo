<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\CartService;
use App\Services\MenuService;
use App\Services\OrderService;
use App\Services\PromoService;

/** Customer menu (P1-MENU-03 to 06): grouped by category, search and filters combine. */
final class MenuController extends Controller
{
    public function index(Request $request): Response
    {
        $user = Auth::require(['customer']);
        // Table or counter choice from the home screen / QR link is remembered.
        $mode = (string) $request->query('mode', '');
        if ($mode === 'counter') {
            Session::forget('ordering_table');
            Session::put('ordering_mode', 'counter');
        } elseif ($mode === 'table') {
            Session::put('ordering_mode', 'table');
        }
        $q = trim((string) $request->query('q', ''));
        $categoryId = $request->query('category');
        $tagId = $request->query('tag');
        return $this->view('customer/menu', [
            'activeNav' => 'menu',
            'title' => 'Menu · Order Karo',
            'heroTitle' => __('Menu'),
            'heroSub' => Session::get('ordering_table')
                ? __('Ordering for table') . ' ' . Session::get('ordering_table')
                : __('Order at your table or collect at the counter.'),
            'catalog' => MenuService::catalog(false, $q, $categoryId ? (int) $categoryId : null, $tagId ? (int) $tagId : null),
            'categories' => Database::fetchAll(
                'SELECT * FROM menu_categories WHERE is_active = TRUE AND is_hidden = FALSE ORDER BY sort_order, name'
            ),
            'tags' => MenuService::tags(),
            'q' => $q,
            'categoryId' => $categoryId ? (int) $categoryId : null,
            'tagId' => $tagId ? (int) $tagId : null,
            'cartCount' => CartService::count((int) $user['id']),
            'combos' => array_values(array_filter(
                PromoService::combos(),
                fn (array $combo) => $q === '' || stripos($combo['name'], $q) !== false
                    || stripos((string) ($combo['name_ur'] ?? ''), $q) !== false
            )),
            'favouriteIds' => OrderService::favouriteIds((int) $user['id']),
        ]);
    }

    /** Item detail with option groups, tags and the add-to-cart form. */
    public function show(Request $request, string $id): Response
    {
        $user = Auth::require(['customer']);
        $item = MenuService::itemForSale((int) $id);
        if ($item === null) {
            $this->notFound('That item is not on the menu.');
        }
        return $this->view('customer/item', [
            'activeNav' => 'menu',
            'title' => $item['name'] . ' · Order Karo',
            'heroTitle' => MenuService::displayName($item),
            'heroSub' => $item['category_name'],
            'item' => $item,
            'cartCount' => CartService::count((int) $user['id']),
            'isFavourite' => in_array((int) $item['id'], OrderService::favouriteIds((int) $user['id']), true),
        ]);
    }

    /** Combo detail with category choices (GET /menu/combos/{id}). */
    public function combo(Request $request, string $id): Response
    {
        $user = Auth::require(['customer']);
        $combo = PromoService::combo((int) $id);
        if ($combo === null || (int) $combo['is_active'] !== 1) {
            $this->notFound('That combo is not available.');
        }
        $catalogByCategory = [];
        foreach (MenuService::catalog() as $category) {
            $catalogByCategory[(int) $category['id']] = $category['items'];
        }
        foreach ($combo['components'] as &$component) {
            $component['choice_items'] = empty($component['category_id'])
                ? []
                : ($catalogByCategory[(int) $component['category_id']] ?? []);
            $component['fixed_item'] = empty($component['menu_item_id'])
                ? null
                : MenuService::itemForSale((int) $component['menu_item_id']);
        }
        unset($component);
        return $this->view('customer/combo', [
            'activeNav' => 'menu',
            'title' => $combo['name'] . ' · Order Karo',
            'heroTitle' => MenuService::displayName($combo),
            'heroSub' => __('Combo'),
            'combo' => $combo,
            'cartCount' => CartService::count((int) $user['id']),
        ]);
    }
}
