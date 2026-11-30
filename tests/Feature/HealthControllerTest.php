<?php

use App\Http\Controllers\HealthController;
use App\Recognition\PreprocessConfig;

it('reports ok when the model is loaded', function () {
    fakeClassifier();

    $this->getJson(route('api.v1.health'))
        ->assertOk()
        ->assertExactJson(['data' => [
            'status' => 'ok',
            'model_loaded' => true,
            'model_version' => 'khcr-v2',
            'input_size' => app(PreprocessConfig::class)->size,
            'ffi_enabled' => HealthController::ffiEnabled(),
        ]]);
});

it('returns 503 and degraded when the model is not loaded', function () {
    fakeClassifier()->notReady();

    $this->getJson(route('api.v1.health'))
        ->assertServiceUnavailable()
        ->assertJsonPath('data.status', 'degraded')
        ->assertJsonPath('data.model_loaded', false);
});

it('answers 404 when the API is switched off', function () {
    config(['hcr.api_enabled' => false]);

    $this->getJson(route('api.v1.health'))->assertNotFound();
});
