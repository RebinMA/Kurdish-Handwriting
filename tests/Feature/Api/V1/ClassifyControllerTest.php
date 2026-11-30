<?php

use Illuminate\Http\UploadedFile;

it('returns the top 3 predictions, most probable first', function () {
    fakeClassifier();

    $response = $this->postJson(route('api.v1.classify'), ['file' => UploadedFile::fake()->image('letter.png', 64, 64)])
        ->assertOk()
        ->assertJsonStructure(['data' => ['predictions' => [['letter', 'class', 'probability']], 'duration_ms', 'model_version', 'mode']])
        ->assertJsonPath('data.mode', 'server')
        ->assertJsonPath('data.predictions.0.class', '03')
        ->assertJsonPath('data.predictions.0.letter', 'ب')
        ->assertJsonPath('data.predictions.1.class', '05')
        ->assertJsonPath('data.predictions.2.class', '04');

    $probabilities = array_column($response->json('data.predictions'), 'probability');
    expect($probabilities)->toHaveCount(3)
        ->and($probabilities)->toBe(collect($probabilities)->sortDesc()->values()->all());
});

it('returns letters as UTF-8, not escaped', function () {
    fakeClassifier();

    $this->post(route('api.v1.classify'), ['file' => UploadedFile::fake()->image('letter.png', 64, 64)], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertSee('"letter":"ب"', escape: false);
});

it('returns top_k predictions', function (int $topK) {
    fakeClassifier();

    $this->postJson(route('api.v1.classify'), ['file' => UploadedFile::fake()->image('letter.png', 64, 64), 'top_k' => $topK])
        ->assertOk()
        ->assertJsonCount($topK, 'data.predictions');
})->with([1, 5]);

it('rejects invalid input with 422', function (array $payload) {
    fakeClassifier();

    $this->postJson(route('api.v1.classify'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');
})->with([
    'missing file' => [[]],
    'not an image' => [['file' => UploadedFile::fake()->create('letter.pdf', 10, 'application/pdf')]],
    'top_k too small' => [['file' => UploadedFile::fake()->image('a.png', 64, 64), 'top_k' => 0]],
    'top_k too large' => [['file' => UploadedFile::fake()->image('a.png', 64, 64), 'top_k' => 6]],
]);

it('returns 413 above the upload limit', function () {
    config(['hcr.max_upload_kb' => 100]);

    $this->postJson(route('api.v1.classify'), ['file' => UploadedFile::fake()->image('big.png', 400, 400)->size(200)])
        ->assertStatus(413)
        ->assertJsonPath('error.code', 'file_too_large');
});

it('returns 429 after the configured number of requests per IP', function () {
    config(['hcr.rate_per_minute' => 1]);
    fakeClassifier();

    $this->postJson(route('api.v1.classify'), ['file' => UploadedFile::fake()->image('a.png', 64, 64)])->assertOk();

    $this->postJson(route('api.v1.classify'), ['file' => UploadedFile::fake()->image('b.png', 64, 64)])
        ->assertTooManyRequests()
        ->assertJsonPath('error.code', 'rate_limited');
});

it('answers 404 when the API is switched off', function () {
    config(['hcr.api_enabled' => false]);
    fakeClassifier();

    $this->postJson(route('api.v1.classify'), ['file' => UploadedFile::fake()->image('a.png', 64, 64)])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'not_found');
});
