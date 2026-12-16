<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

/**
 * The entry screens: a landing for visitors, the customer home and a health check.
 */
final class HomeController extends Controller
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        if ($user !== null) {
            return $this->redirect(Auth::home((string) $user['role']));
        }
        $preview = [];
        try {
            $preview = Database::fetchAll(
                'SELECT mi.name, mi.name_ur, mi.price_paisa, mi.thumb_path, c.name AS category_name FROM menu_items mi
                 JOIN menu_categories c ON c.id = mi.category_id
                 WHERE mi.is_active = TRUE AND c.is_active = TRUE AND c.is_hidden = FALSE AND mi.manual_sold_out = FALSE AND mi.auto_sold_out = FALSE AND mi.availability <> \'counter_only\'
                 ORDER BY mi.sort_order LIMIT 6'
            );
        } catch (\Throwable) {
            $preview = [];
        }
        return $this->view('home/landing', ['cafeName' => \App\Core\Settings::get('cafe_name'), 'preview' => $preview, 'hours' => \App\Core\Settings::get('opening_hours')]);
    }

    /** Customer home: greeting, table or counter choice, order again, popular items. */
    public function customerHome(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $userId = (int) $user['id'];
        $lastOrder = Database::fetch(
            'SELECT o.public_id, o.number, o.table_number, o.total_paisa, o.created_at
             FROM orders o WHERE o.customer_user_id = ? AND o.status <> ? ORDER BY o.placed_at DESC LIMIT 1',
            [$userId, 'cancelled']
        );
        $popular = Database::fetchAll(
            'SELECT mi.id, mi.name, mi.name_ur, mi.description, mi.description_ur, mi.price_paisa, mi.thumb_path, mi.image_path, c.name AS category_name
             FROM menu_items mi
             JOIN menu_categories c ON c.id = mi.category_id
             WHERE mi.is_active = TRUE AND c.is_active = TRUE AND c.is_hidden = FALSE AND mi.manual_sold_out = FALSE AND mi.auto_sold_out = FALSE AND mi.availability <> \'counter_only\'
             ORDER BY mi.sort_order LIMIT 5'
        );
        $categories = Database::fetchAll(
            'SELECT id, name FROM menu_categories
             WHERE is_active = TRUE AND is_hidden = FALSE
             ORDER BY sort_order, name'
        );
        $tableFromLink = $request->query('table');
        $validTable = $tableFromLink !== null && Database::exists('SELECT 1 FROM cafe_tables WHERE number = ? AND is_active = TRUE', [(string) $tableFromLink])
            ? (string) $tableFromLink : null;
        if ($validTable !== null) {
            \App\Core\Session::put('ordering_table', $validTable);
            \App\Core\Session::put('ordering_mode', 'table');
        }
        return $this->view('customer/home', [
            'heroTitle' => Clock::greeting() . ', ' . explode(' ', (string) $user['full_name'])[0],
            'heroSub' => __('What would you like today?'),
            'activeNav' => 'home',
            'lastOrder' => $lastOrder,
            'popular' => $popular,
            'categories' => $categories,
            'tableFromLink' => $validTable,
            'walletBalance' => \App\Services\WalletService::balance($userId),
            'loyaltyPoints' => \App\Services\LoyaltyService::balance($userId),
            'unreadNotifications' => \App\Services\NotificationService::unreadCountForUser($userId),
            'favouriteCount' => count(\App\Services\OrderService::favouriteIds($userId)),
            'combos' => \App\Services\PromoService::combos(),
        ]);
    }

    /** Readiness probe: verifies database connectivity before reporting ready. */
    public function health(Request $request): Response
    {
        try {
            Database::value('SELECT 1');
            // Scheduler: only counts as a problem when a run happened before and then stopped.
            $jobs = Database::tableExists('job_runs') ? \App\Services\JobService::status() : ['state' => 'unknown', 'age_seconds' => null];
            $stale = $jobs['state'] === 'stale';
            return $this->json([
                'status' => $stale ? 'degraded' : 'ok',
                'ok' => !$stale,
                'database' => 'connected',
                'jobs' => $jobs['state'],
                'jobs_age_seconds' => $jobs['age_seconds'],
                'time' => Clock::now(),
            ], $stale ? 503 : 200);
        } catch (\Throwable $e) {
            return $this->json([
                'status' => 'degraded',
                'ok' => false,
                'database' => 'disconnected',
                'time' => Clock::now(),
            ], 503);
        }
    }
}
