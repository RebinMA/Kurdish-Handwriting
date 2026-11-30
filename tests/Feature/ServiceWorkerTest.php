<?php

it('serves the service worker as JavaScript with the precache list', function () {
    $response = $this->get(route('service-worker'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=utf-8');

    expect($response->getContent())
        ->toContain('const CACHE = "khcr-khcr-v2-')
        ->toContain('/models/khcr-v2.onnx?v=khcr-v2-')
        ->toContain('/models/labels.json?v=khcr-v2-')
        ->toContain('/models/preprocess.json?v=khcr-v2-');
});

it('names the cache after the model version, so a new model replaces it', function () {
    $first = $this->get(route('service-worker'))->getContent();

    config(['hcr.model_version' => 'khcr-v3']);

    expect($this->get(route('service-worker'))->getContent())
        ->toContain('const CACHE = "khcr-khcr-v3-')
        ->not->toBe($first);
});

it('precaches the built demo assets and the ONNX Runtime WASM file', function () {
    $content = $this->get(route('service-worker'))->getContent();

    expect($content)->toContain('/build/assets/demo-')
        ->toContain('/build/assets/ort-wasm-simd-threaded-')
        ->toContain('.woff2');
})->skip(fn () => ! is_file(public_path('build/manifest.json')), 'Frontend assets are not built.');

it('changes the model URL and cache name when the model file changes', function () {
    $model = public_path('models/khcr-v2.onnx');
    $original = (string) file_get_contents($model);
    $before = $this->get(route('service-worker'))->getContent();

    try {
        file_put_contents($model, $original.'changed');

        expect($this->get(route('service-worker'))->getContent())->not->toBe($before);
    } finally {
        file_put_contents($model, $original);
    }
});
