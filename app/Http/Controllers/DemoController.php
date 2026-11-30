<?php

namespace App\Http\Controllers;

use App\Contracts\CharacterClassifier;
use App\Http\Requests\ClassifyImageRequest;
use App\Http\Resources\ClassificationResultResource;
use App\Providers\RecognitionServiceProvider;
use Illuminate\Contracts\View\View;
use Illuminate\Routing\Attributes\Controllers\Middleware;

#[Middleware('throttle:hcr-demo', only: ['classify'])]
class DemoController extends Controller
{
    /**
     * The drawing and upload page.
     */
    public function show(): View
    {
        $version = (string) config('hcr.model_version');

        return view('demo', [
            'serverModeEnabled' => (bool) config('hcr.server_mode'),
            'maxUploadKb' => (int) config('hcr.max_upload_kb'),
            'modelVersion' => $version,
            'modelUrl' => self::publicModelUrl('hcr.model_path', $version),
            'labelsUrl' => self::publicModelUrl('hcr.labels_path', $version),
            'preprocessUrl' => self::publicModelUrl('hcr.preprocess_path', $version),
            'githubUrl' => config('hcr.github_url'),
            'canonicalUrl' => SeoController::absoluteUrl(),
            'shareImageUrl' => SeoController::absoluteUrl('og-image.png'),
        ]);
    }

    /**
     * Classify a drawing or upload for the demo's server mode. Nothing is stored.
     */
    public function classify(ClassifyImageRequest $request, CharacterClassifier $classifier): ClassificationResultResource
    {
        abort_unless(config('hcr.server_mode'), 404);

        return new ClassificationResultResource(
            $classifier->classify((string) $request->file('file')?->getRealPath(), $request->topK()),
        );
    }

    /**
     * The browser URL of a model file under public/models. The query string holds the
     * model version and a hash of the file, so any new file replaces cached copies.
     */
    public static function publicModelUrl(string $configKey, string $version): string
    {
        $path = RecognitionServiceProvider::path($configKey);
        $hash = is_file($path) ? '-'.substr((string) hash_file('xxh128', $path), 0, 12) : '';

        return asset('models/'.basename($path)).'?v='.rawurlencode($version.$hash);
    }
}
