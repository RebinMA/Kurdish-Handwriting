<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Model Files
    |--------------------------------------------------------------------------
    |
    | The ONNX model, labels and preprocessing definition written by
    | `python -m khcr.export`. The browser loads the same files from
    | public/models for the on-device mode. Relative paths are resolved
    | from the application root.
    |
    */

    'model_path' => env('HCR_MODEL_PATH', 'public/models/khcr-v2.onnx'),

    'labels_path' => env('HCR_LABELS_PATH', 'public/models/labels.json'),

    'preprocess_path' => env('HCR_PREPROCESS_PATH', 'public/models/preprocess.json'),

    'model_version' => env('HCR_MODEL_VERSION', 'khcr-v2'),

    /*
    |--------------------------------------------------------------------------
    | ONNX Runtime
    |--------------------------------------------------------------------------
    |
    | The ONNX Runtime shared library loaded through FFI (PHP needs
    | ffi.enable=true, or "preload" under the CLI). Empty uses the
    | ankane/onnxruntime default under vendor/. The library ships in the
    | official `onnxruntime` Python wheel as onnxruntime/capi/libonnxruntime.*
    | (see the README). Relative paths are resolved from the application root.
    |
    */

    'onnxruntime_lib' => env('HCR_ONNXRUNTIME_LIB'),

    /*
    |--------------------------------------------------------------------------
    | API
    |--------------------------------------------------------------------------
    |
    | The /api/v1 endpoints answer 404 unless this is on. The web demo works
    | either way.
    |
    */

    'api_enabled' => (bool) env('HCR_API_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Demo Server Mode
    |--------------------------------------------------------------------------
    |
    | Off: the demo runs the model only in the browser, and /demo/classify
    | answers 404. On: the demo also offers "Server" mode.
    |
    */

    'server_mode' => (bool) env('HCR_SERVER_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | Uploads and Rate Limits
    |--------------------------------------------------------------------------
    |
    | Requests per minute per IP, shared by the API and the demo endpoint.
    | The upload limit is in kilobytes.
    |
    */

    'rate_per_minute' => (int) env('HCR_RATE_PER_MINUTE', 60),

    'max_upload_kb' => (int) env('HCR_MAX_UPLOAD_KB', 2048),

    /*
    |--------------------------------------------------------------------------
    | Web Demo
    |--------------------------------------------------------------------------
    |
    | The source repository linked from the demo page footer (hidden when empty).
    |
    */

    'github_url' => env('HCR_GITHUB_URL', 'https://github.com/RebinMA/Kurdish-Handwriting'),

];
