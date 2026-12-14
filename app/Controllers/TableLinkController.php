<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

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
            return $this->redirect('/sign-in?next=' . rawurlencode('/menu?mode=table'),
                'Table ' . $table['number'] . ' selected. Sign in to order.');
        }
        if ($user['role'] === 'customer') {
            return $this->redirect('/home?table=' . rawurlencode((string) $table['number']));
        }
        return $this->redirect('/tables');
    }
}
