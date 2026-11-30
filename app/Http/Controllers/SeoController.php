<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class SeoController extends Controller
{
    /**
     * robots.txt: index the demo, keep crawlers out of endpoints and account pages.
     */
    public function robots(): Response
    {
        $lines = [
            'User-agent: *',
            'Disallow: /api/',
            'Disallow: /demo/',
            'Disallow: /login',
            'Disallow: /register',
            'Disallow: /forgot-password',
            'Disallow: /reset-password',
            'Disallow: /dashboard',
            'Disallow: /settings',
            '',
            'Sitemap: '.self::absoluteUrl('sitemap.xml'),
        ];

        return response(implode("\n", $lines)."\n", headers: ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * sitemap.xml with the one public page.
     */
    public function sitemap(): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n"
            .'  <url><loc>'.e(self::absoluteUrl()).'</loc></url>'."\n"
            .'</urlset>'."\n";

        return response($xml, headers: ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /**
     * An absolute URL on the configured APP_URL, so crawlers always see the canonical host.
     */
    public static function absoluteUrl(string $path = ''): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }
}
