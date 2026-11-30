<?php

namespace App\Providers;

use App\Contracts\CharacterClassifier;
use App\Recognition\Labels;
use App\Recognition\OnnxClassifier;
use App\Recognition\PreprocessConfig;
use App\Recognition\Preprocessor;
use Illuminate\Support\ServiceProvider;

class RecognitionServiceProvider extends ServiceProvider
{
    /**
     * Register the labels, preprocessing and classifier, each loaded once per process.
     */
    public function register(): void
    {
        $this->app->singleton(Labels::class, fn (): Labels => Labels::fromFile(self::path('hcr.labels_path')));

        $this->app->singleton(PreprocessConfig::class, fn (): PreprocessConfig => PreprocessConfig::fromFile(self::path('hcr.preprocess_path')));

        $this->app->singleton(Preprocessor::class, fn ($app): Preprocessor => new Preprocessor($app->make(PreprocessConfig::class)));

        $this->app->singleton(CharacterClassifier::class, fn ($app): OnnxClassifier => new OnnxClassifier(
            modelPath: self::path('hcr.model_path'),
            labels: $app->make(Labels::class),
            preprocessor: $app->make(Preprocessor::class),
            modelVersion: (string) config('hcr.model_version'),
            libraryPath: config('hcr.onnxruntime_lib') ? self::path('hcr.onnxruntime_lib') : null,
        ));
    }

    /**
     * A configured path, resolved from the application root when relative.
     */
    public static function path(string $key): string
    {
        $path = (string) config($key);

        return str_starts_with($path, '/') ? $path : base_path($path);
    }
}
