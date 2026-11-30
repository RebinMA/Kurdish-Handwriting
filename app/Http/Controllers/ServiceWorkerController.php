<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class ServiceWorkerController extends Controller
{
    /**
     * The service worker, with the exact list of files to precache for offline use.
     *
     * The cache name contains the model version and a hash of the file list, so a
     * new model or a new build replaces the old cache.
     */
    public function __invoke(): Response
    {
        $version = (string) config('hcr.model_version');
        $precache = [
            route('home', absolute: false),
            ...array_map(
                fn (string $key): string => self::relative(DemoController::publicModelUrl($key, $version)),
                ['hcr.model_path', 'hcr.labels_path', 'hcr.preprocess_path'],
            ),
            '/site.webmanifest',
            '/icon-192.png',
            '/icon-512.png',
            ...self::buildAssets(),
        ];

        $cacheName = 'khcr-'.$version.'-'.substr(hash('sha256', implode("\n", $precache)), 0, 12);

        return response()
            ->view('service-worker', ['cacheName' => $cacheName, 'precache' => $precache])
            ->header('Content-Type', 'application/javascript; charset=utf-8')
            ->header('Cache-Control', 'no-cache');
    }

    /**
     * The path and query string of an absolute URL.
     */
    private static function relative(string $url): string
    {
        return parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    /**
     * The built CSS, JS, WASM and font files the demo page needs, from the Vite manifests,
     * including chunks that are imported dynamically.
     *
     * @return list<string>
     */
    public static function buildAssets(): array
    {
        $manifestPath = public_path('build/manifest.json');

        if (! is_file($manifestPath)) {
            return [];
        }

        /** @var array<string, array{file: string, css?: list<string>, assets?: list<string>, imports?: list<string>, dynamicImports?: list<string>}> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $files = [];
        $pending = ['resources/js/demo.js', 'resources/css/demo.css'];

        while (($key = array_pop($pending)) !== null) {
            $chunk = $manifest[$key] ?? null;

            if ($chunk === null || in_array($chunk['file'], $files, true)) {
                continue;
            }

            array_push($files, $chunk['file'], ...($chunk['css'] ?? []), ...($chunk['assets'] ?? []));
            // Dynamic imports too: the on-device engine and its WASM file load on first use.
            array_push($pending, ...($chunk['imports'] ?? []), ...($chunk['dynamicImports'] ?? []));
        }

        $urls = array_map(fn (string $file): string => '/build/'.$file, $files);

        $fontsPath = public_path('build/fonts-manifest.json');

        if (is_file($fontsPath)) {
            /** @var array{style?: array{file: string, familyStyles?: array<string, string>}} $fonts */
            $fonts = json_decode((string) file_get_contents($fontsPath), true, flags: JSON_THROW_ON_ERROR);

            if (isset($fonts['style'])) {
                $urls[] = '/build/'.$fonts['style']['file'];
                preg_match_all('#/build/assets/[^"\')\s]+\.woff2#', implode("\n", $fonts['style']['familyStyles'] ?? []), $matches);
                array_push($urls, ...$matches[0]);
            }
        }

        return array_values(array_unique($urls));
    }
}
