<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\OrderService;
use App\Services\TableService;

/** Table board for staff (TBL-03/04): Free, Occupied, Awaiting payment, Ready. */
final class TableBoardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = Auth::require(['order_taker', 'admin']);
        $area = trim((string) $request->query('area', ''));
        $board = TableService::board(true);
        if ($area !== '') {
            $board = array_values(array_filter($board, fn (array $t) => ($t['area'] ?? '') === $area));
        }
        $data = [
            'title' => 'Table board · Order Karo',
            'screenTitle' => 'Table board',
            'board' => $board,
            'areas' => TableService::areas(),
            'area' => $area,
            'isAdmin' => $user['role'] === 'admin',
            'detail' => OrderService::tableBoard(),
        ];
        if ($user['role'] === 'admin') {
            $data['activeNav'] = 'tables';
            return $this->view('tables/board', $data, 'admin');
        }
        return $this->view('tables/board', $data);
    }

    public function data(Request $request): Response
    {
        Auth::require(['order_taker', 'admin']);
        return $this->json(['board' => TableService::board(true)]);
    }
}
