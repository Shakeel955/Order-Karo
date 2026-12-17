<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\CampaignService;

/** A customer chooses whether to get offers by email. */
final class OffersController extends Controller
{
    public function update(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $on = (string) $request->input('offers', '') === '1';
        CampaignService::setOptIn((int) $user['id'], $on);
        return $this->redirect('/profile', $on ? 'You will get offers by email.' : 'Offers by email are off.');
    }
}
