<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Starting data. base() is what every installation needs. demo() adds accounts, a menu and
 * tables for development and demonstrations, and only runs outside production.
 */
final class Seeder
{
    /** Demo password for every seeded account. Development only. */
    public const DEMO_PASSWORD = 'password123';

    public static function base(): void
    {
        $now = now_utc();
        foreach (['customer' => 'Customer', 'order_taker' => 'Order Taker', 'kitchen_staff' => 'Kitchen Staff', 'admin' => 'Admin'] as $code => $name) {
            Database::run('INSERT IGNORE INTO roles (code, name) VALUES (?, ?)', [$code, $name]);
        }
        $methods = [
            ['id_password', 'Student ID or username with password', 'All four roles', 1],
            ['mobile_password', 'Mobile number with password', 'Verified numbers only', 2],
            ['mobile_otp', 'Mobile number with one-time code', 'SMS first, WhatsApp later', 3],
            ['google', 'Sign in with Google', 'Any Google account the user links', 4],
        ];
        // Payment method switches (P3-GW-02) and expense categories (P3-EXP-02).
        if (Database::value("SHOW TABLES LIKE 'payment_methods'") !== null) {
            $paymentMethods = [
                ['card', 'Card (online)', 1], ['cash', 'Cash at counter', 2],
                ['bank_transfer', 'Bank transfer', 3], ['wallet', 'Wallet', 4],
                ['jazzcash', 'JazzCash', 5], ['easypaisa', 'Easypaisa', 6],
            ];
            foreach ($paymentMethods as [$code, $name, $order]) {
                Database::run(
                    'INSERT INTO payment_methods (code, name, is_enabled, sort_order) VALUES (?, ?, 1, ?)
                     ON DUPLICATE KEY UPDATE name = VALUES(name)',
                    [$code, $name, $order]
                );
            }
        }
        if (Database::value("SHOW TABLES LIKE 'expense_categories'") !== null) {
            ExpenseService::ensureDefaults();
        }
        foreach ($methods as [$code, $name, $description, $order]) {
            Database::run(
                'INSERT INTO login_methods (code, name, description, is_enabled, sort_order) VALUES (?, ?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)',
                [$code, $name, $description, $order]
            );
        }
    }

    public static function demo(): void
    {
        $now = now_utc();
        $password = password_hash(self::DEMO_PASSWORD, PASSWORD_DEFAULT);

        $accounts = [
            ['username' => 'admin', 'full_name' => 'Sana Ahmed', 'role' => 'admin'],
            ['username' => 'hira', 'full_name' => 'Hira Malik', 'role' => 'order_taker'],
            ['username' => 'omar', 'full_name' => 'Omar Farooq', 'role' => 'kitchen_staff'],
            ['student_id' => '2024-0153', 'full_name' => 'Ayesha Khan', 'role' => 'customer', 'class_name' => 'Class 11-B', 'mobile_number' => '+923001234567'],
            ['student_id' => '2024-0211', 'full_name' => 'Sara Iqbal', 'role' => 'customer', 'class_name' => 'Class 10-A', 'mobile_number' => '+923009876543'],
        ];
        foreach ($accounts as $account) {
            $exists = isset($account['username'])
                ? Database::exists('SELECT 1 FROM users WHERE username = ?', [$account['username']])
                : Database::exists('SELECT 1 FROM users WHERE student_id = ?', [$account['student_id']]);
            if ($exists) {
                continue;
            }
            Database::insert('users', $account + [
                'password_hash' => $password,
                'mobile_verified_at' => isset($account['mobile_number']) ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        self::menu();
        self::tables();
        self::fullProjectDemo();
    }

    /** Demo data for Phases 2-5: stock, recipes, combo, promo, supplier, PIN. */
    private static function fullProjectDemo(): void
    {
        $now = now_utc();
        // Demo Order Taker PIN is 1234 (development only, see README).
        Database::run(
            "UPDATE users SET pin_hash = COALESCE(pin_hash, ?) WHERE username = 'hira'",
            [password_hash('1234', PASSWORD_DEFAULT)]
        );
        if (Database::value("SHOW TABLES LIKE 'stock_items'") === null) {
            return;
        }
        if ((int) Database::value('SELECT COUNT(*) FROM stock_items') > 0) {
            return;
        }
        $admin = Database::fetch("SELECT * FROM users WHERE username = 'admin'");
        $stock = [];
        $definitions = [
            // name, unit, opening, low threshold, perishable
            ['Milk', 'litre', 20, 5, true],
            ['Tea leaves', 'kg', 2, 0.5, false],
            ['Sugar', 'kg', 10, 2, false],
            ['Coffee', 'kg', 3, 0.5, false],
            ['Chicken', 'kg', 15, 3, true],
            ['Bread', 'piece', 60, 12, true],
            ['Cheese', 'kg', 4, 1, true],
            ['Cold drink cans', 'piece', 48, 12, false],
            ['Biscuit packs', 'piece', 40, 10, false],
            ['Chips packs', 'piece', 40, 10, false],
            ['Chocolate bars', 'piece', 24, 6, false],
            ['Samosa pastry', 'piece', 80, 20, true],
        ];
        foreach ($definitions as [$name, $unit, $opening, $threshold, $perishable]) {
            $stock[$name] = StockService::saveItem([
                'name' => $name, 'unit' => $unit, 'low_threshold' => $threshold,
                'is_perishable' => $perishable, 'opening_quantity' => $opening,
            ], null, $admin);
        }
        $itemId = static fn (string $name) => (int) Database::value('SELECT id FROM menu_items WHERE name = ?', [$name]);
        // Inventory items deduct their linked stock item directly (P2-STK-04).
        foreach ([
            'Cold drink' => 'Cold drink cans', 'Biscuits' => 'Biscuit packs',
            'Chips' => 'Chips packs', 'Chocolate' => 'Chocolate bars',
        ] as $menuName => $stockName) {
            Database::update('menu_items', ['stock_item_id' => $stock[$stockName]], ['id' => $itemId($menuName)]);
        }
        // Recipes (P2-STK-02).
        StockService::saveRecipe($itemId('Chai'), [
            $stock['Milk'] => 0.15, $stock['Tea leaves'] => 0.005, $stock['Sugar'] => 0.01,
        ], $admin);
        StockService::saveRecipe($itemId('Cold Coffee'), [
            $stock['Milk'] => 0.2, $stock['Coffee'] => 0.015, $stock['Sugar'] => 0.02,
        ], $admin);
        StockService::saveRecipe($itemId('Chicken Sandwich'), [
            $stock['Chicken'] => 0.08, $stock['Bread'] => 2,
        ], $admin);
        StockService::saveRecipe($itemId('Samosa (2 pcs)'), [
            $stock['Samosa pastry'] => 2,
        ], $admin);
        // "Extra cheese" uses 20 g of cheese (P2-STK-03).
        $extraCheese = Database::value("SELECT id FROM options WHERE name = 'Extra cheese'");
        if ($extraCheese !== null) {
            StockService::saveOptionIngredients((int) $extraCheese, [$stock['Cheese'] => 0.02], $admin);
        }
        // Urdu names for the demo menu (P4-I18N-02).
        $urdu = [
            'Chai' => 'چائے', 'Cold Coffee' => 'ٹھنڈی کافی', 'Cold drink' => 'ٹھنڈا مشروب',
            'Chicken Sandwich' => 'چکن سینڈوچ', 'Samosa (2 pcs)' => 'سموسہ (2 عدد)',
            'Biscuits' => 'بسکٹ', 'Chips' => 'چپس', 'Chocolate' => 'چاکلیٹ',
        ];
        foreach ($urdu as $name => $nameUr) {
            Database::run('UPDATE menu_items SET name_ur = ? WHERE name = ?', [$nameUr, $name]);
        }
        foreach (['Hot drinks' => 'گرم مشروبات', 'Cold drinks' => 'ٹھنڈے مشروبات', 'Snacks' => 'اسنیکس'] as $name => $nameUr) {
            Database::run('UPDATE menu_categories SET name_ur = ? WHERE name = ?', [$nameUr, $name]);
        }
        // Combo, promo, supplier demos.
        PromoService::saveCombo([
            'name' => 'Chai + Samosa Combo', 'name_ur' => 'چائے + سموسہ کمبو',
            'description' => 'Chai with two samosas at one bundle price.',
            'price_paisa' => 15000,
        ], [
            ['menu_item_id' => $itemId('Chai'), 'quantity' => 1],
            ['menu_item_id' => $itemId('Samosa (2 pcs)'), 'quantity' => 1],
        ], null, $admin);
        PromoService::savePromo([
            'code' => 'WELCOME10', 'kind' => 'percent', 'value' => 10,
            'per_customer_limit' => 3, 'minimum_order_paisa' => 20000,
            'combine_with_account_discount' => 1, 'combine_with_happy_hour' => 1,
        ], null, $admin);
        PurchasingService::saveSupplier([
            'name' => 'Fresh Foods Wholesale', 'contact' => '0300-1234567',
            'payment_terms' => '7 days',
        ], [$stock['Milk'], $stock['Chicken'], $stock['Bread'], $stock['Cheese']], null, $admin);
        // A perishable batch so expiry screens have demo data.
        StockService::receiveBatch(
            $stock['Milk'], 10, 'MILK-DEMO-1',
            gmdate('Y-m-d', strtotime('+5 days')), 18000, null, $admin
        );
    }

    private static function menu(): void
    {
        if (Database::value('SELECT COUNT(*) FROM menu_categories') > 0) {
            return;
        }
        $now = now_utc();

        $tags = [];
        foreach (['Veg', 'Halal', 'Spicy', 'Contains nuts'] as $index => $name) {
            $tags[$name] = Database::insert('item_tags', ['name' => $name, 'sort_order' => $index]);
        }

        $groups = [
            'Bread' => ['single', true, [['White bread', 0], ['Brown bread', 0]]],
            'Sauces' => ['multiple', false, [['Garlic mayo', 2000], ['Hot sauce', 0]]],
            'Extras' => ['multiple', false, [['Extra cheese', 4000]]],
        ];
        $groupIds = [];
        $optionIds = [];
        foreach ($groups as $name => [$selection, $required, $options]) {
            $groupIds[$name] = Database::insert('option_groups', [
                'name' => $name, 'selection' => $selection, 'is_required' => $required ? 1 : 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($options as $index => [$optionName, $paisa]) {
                $optionIds[$name][$optionName] = Database::insert('options', [
                    'group_id' => $groupIds[$name], 'name' => $optionName, 'price_add_on_paisa' => $paisa, 'sort_order' => $index,
                ]);
            }
        }

        $categories = [
            'Hot drinks' => [
                ['Chai', 8000, 'kitchen', 'Doodh patti, brewed strong.', ['Veg', 'Halal']],
            ],
            'Cold drinks' => [
                ['Cold Coffee', 24000, 'kitchen', 'Chilled coffee with milk and ice.', ['Veg']],
                ['Cold drink', 9000, 'inventory', 'Chilled bottled soft drink.', ['Veg', 'Halal'], ['shelf' => true, 'barcode' => '8964000123456']],
            ],
            'Snacks' => [
                ['Chicken Sandwich', 28000, 'kitchen', 'Grilled chicken, lettuce and tomato.', ['Halal'], ['groups' => ['Bread', 'Sauces', 'Extras']]],
                ['Samosa (2 pcs)', 10000, 'kitchen', 'Two crisp vegetable samosas.', ['Veg', 'Spicy']],
                ['Club Sandwich', 32000, 'kitchen', 'Triple-layer chicken club with fries.', ['Halal'], ['sold_out' => true]],
                ['Biscuits', 4000, 'inventory', 'Pack of tea biscuits.', ['Veg'], ['shelf' => true, 'barcode' => '8964000234567']],
                ['Chips', 6000, 'inventory', 'Salted crisps, 30 g pack.', ['Veg', 'Halal'], ['shelf' => true, 'barcode' => '8964000345678']],
                ['Chocolate', 8000, 'inventory', 'Milk chocolate bar.', ['Veg', 'Contains nuts'], ['shelf' => true, 'barcode' => '8964000456789', 'sold_out' => true]],
            ],
        ];

        $categoryOrder = 0;
        foreach ($categories as $categoryName => $items) {
            $categoryId = Database::insert('menu_categories', [
                'name' => $categoryName, 'sort_order' => $categoryOrder++, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($items as $index => $item) {
                [$name, $paisa, $source, $description, $itemTags] = $item;
                $extra = $item[5] ?? [];
                $itemId = Database::insert('menu_items', [
                    'category_id' => $categoryId,
                    'name' => $name,
                    'description' => $description,
                    'price_paisa' => $paisa,
                    'fulfilment_source' => $source,
                    'manual_sold_out' => !empty($extra['sold_out']) ? 1 : 0,
                    'is_counter_shelf' => !empty($extra['shelf']) ? 1 : 0,
                    'barcode' => $extra['barcode'] ?? null,
                    'sort_order' => $index,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                foreach ($itemTags as $tag) {
                    Database::insert('menu_item_tags', ['item_id' => $itemId, 'tag_id' => $tags[$tag]]);
                }
                foreach ($extra['groups'] ?? [] as $groupOrder => $group) {
                    Database::insert('menu_item_option_groups', ['item_id' => $itemId, 'group_id' => $groupIds[$group], 'sort_order' => $groupOrder]);
                }
            }
        }
    }

    private static function tables(): void
    {
        if (Database::value('SELECT COUNT(*) FROM cafe_tables') > 0) {
            return;
        }
        $now = now_utc();
        $areas = [
            'Indoor' => ['A1', 'A2', 'A3', 'B1', 'B2', 'B3', 'C1', 'C2'],
            'Lawn' => ['Lawn-1', 'Lawn-2'],
        ];
        $order = 0;
        foreach ($areas as $area => $numbers) {
            $areaId = Database::insert('table_areas', ['name' => $area, 'sort_order' => $order++]);
            foreach ($numbers as $number) {
                Database::insert('cafe_tables', ['number' => $number, 'area_id' => $areaId, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
}
