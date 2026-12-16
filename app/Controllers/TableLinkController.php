<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Services\RateLimitService;
use App\Services\UserService;

/**
 * Table link / QR landing: /t/A3. Remembers the table, then sends the customer
 * to sign in or straight to the menu. A deactivated table shows a clear message.
 */
final class TableLinkController extends Controller
{
    public function open(Request $request, string $number): Response
    {
        $table = Database::fetch('SELECT * FROM cafe_tables WHERE number = ?', [$number]);
        if ($table === null || !(int) $table['is_active']) {
            // Never leave a switched-off table selected for checkout.
            if ((string) Session::get('ordering_table', '') === (string) $number) {
                Session::forget('ordering_table');
                Session::put('ordering_mode', 'counter');
            }
            return $this->view('customer/table-unavailable', [
                'activeNav' => 'home',
                'title' => 'Table unavailable · Order Karo',
                'heroTitle' => __('Table unavailable'),
                'heroSub' => __('You cannot order from this table right now.'),
                'number' => $number,
                'knownTable' => $table !== null,
            ], Auth::check() && Auth::role() === 'customer' ? 'customer' : 'plain');
        }
        Session::put('ordering_table', (string) $table['number']);
        Session::put('ordering_mode', 'table');
        $user = Auth::user();
        if ($user === null) {
            if (!(bool) Settings::get('guest_ordering_enabled')) {
                return $this->redirect('/sign-in?next=' . rawurlencode('/menu?mode=table'),
                    'Table ' . $table['number'] . ' selected. Sign in to order.');
            }
            return $this->view('auth/table-guest', ['table' => $table, 'title' => 'Table ' . $table['number'] . ' · Order Karo'], 'auth');
        }
        if ($user['role'] === 'customer') {
            return $this->redirect('/home?table=' . rawurlencode((string) $table['number']));
        }
        return $this->redirect('/tables');
    }

    /** Order from this table without an account. The guest has a name, a table and a session, nothing more. */
    public function guest(Request $request, string $number): Response
    {
        if (!(bool) Settings::get('guest_ordering_enabled')) {
            return $this->redirect('/sign-in', 'Please sign in to order.', 'info');
        }
        $table = Database::fetch('SELECT * FROM cafe_tables WHERE number = ?', [$number]);
        if ($table === null || !(int) $table['is_active']) {
            return $this->redirect('/t/' . rawurlencode($number));
        }
        RateLimitService::hit('guest-start:' . $request->ip(), 12, 3600);
        $guest = UserService::createGuest((string) $request->input('name', ''), (string) $table['number']);
        Auth::login($guest);
        Session::put('ordering_table', (string) $table['number']);
        Session::put('ordering_mode', 'table');
        return $this->redirect('/menu?mode=table', 'Welcome! Pick your items for table ' . $table['number'] . '.');
    }
}
