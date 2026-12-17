<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;

/** Public Privacy and Terms pages and robots.txt. */
final class LegalController extends Controller
{
    public function privacy(Request $request): Response
    {
        return $this->page('privacy', 'Privacy policy');
    }

    public function terms(Request $request): Response
    {
        return $this->page('terms', 'Terms of use');
    }

    public function robots(Request $request): Response
    {
        $body = "User-agent: *\nDisallow: /admin\nDisallow: /counter\nDisallow: /kitchen\nDisallow: /api/\nDisallow: /internal/\n";
        return new Response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    private function page(string $name, string $title): Response
    {
        $cafe = (string) Settings::get('cafe_name');
        return $this->view('legal/' . $name, [
            'title' => $title . ' · ' . $cafe,
            'cafe' => $cafe,
            'updated' => '17 December 2026',
        ], 'auth');
    }
}
