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
        ->toContain('/build/assets/on-device-')
        ->toContain('/build/assets/ort-wasm-simd-threaded-')
        ->toContain('.woff2');
})->skip(fn () => ! is_file(public_path('build/manifest.json')), 'Frontend assets are not built.');

it('changes the model URL and cache name when the model file changes', function () {
    $copy = tempnam(sys_get_temp_dir(), 'khcr-model');
    file_put_contents($copy, 'model bytes, version 1');
    config(['hcr.model_path' => $copy]);

    try {
        $before = $this->get(route('service-worker'))->getContent();
        file_put_contents($copy, 'model bytes, version 2');

        expect($this->get(route('service-worker'))->getContent())->not->toBe($before);
    } finally {
        unlink($copy);
    }
});
