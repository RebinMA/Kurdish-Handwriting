<?php

namespace App\Http\Controllers;

use App\Contracts\CharacterClassifier;
use App\Recognition\PreprocessConfig;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /**
     * Report whether the model is loaded, its version and input size, and whether FFI is usable.
     */
    public function __invoke(CharacterClassifier $classifier, PreprocessConfig $preprocess): JsonResponse
    {
        $ready = $classifier->isReady();

        return response()->json([
            'data' => [
                'status' => $ready ? 'ok' : 'degraded',
                'model_loaded' => $ready,
                'model_version' => config('hcr.model_version'),
                'input_size' => $preprocess->size,
                'ffi_enabled' => self::ffiEnabled(),
            ],
        ], $ready ? 200 : 503);
    }

    /**
     * FFI is usable when the extension is loaded and ffi.enable is on, or "preload" under the CLI.
     */
    public static function ffiEnabled(): bool
    {
        if (! extension_loaded('ffi')) {
            return false;
        }

        $setting = strtolower((string) ini_get('ffi.enable'));

        return in_array($setting, ['1', 'on', 'true', 'yes'], true) || ($setting === 'preload' && PHP_SAPI === 'cli');
    }
}
