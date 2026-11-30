<?php

use App\Contracts\CharacterClassifier;
use App\Http\Controllers\HealthController;
use App\Providers\RecognitionServiceProvider;
use App\Recognition\OnnxClassifier;
use Illuminate\Http\UploadedFile;

/**
 * @return array<string, array{array<string, mixed>}>
 */
function onnxGoldenSamples(): array
{
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/shared/golden/manifest.json'), true);

    return collect($manifest['samples'])->mapWithKeys(fn (array $sample): array => [$sample['name'] => [$sample]])->all();
}

beforeEach(function () {
    if (! HealthController::ffiEnabled()) {
        $this->markTestSkipped('PHP FFI is not enabled.');
    }

    if (! is_file(RecognitionServiceProvider::path('hcr.model_path'))) {
        $this->markTestSkipped('The ONNX model is missing; run python -m khcr.export.');
    }

    $this->classifier = app(CharacterClassifier::class);

    if (! $this->classifier->isReady()) {
        $this->markTestSkipped('ONNX Runtime could not be loaded; set HCR_ONNXRUNTIME_LIB.');
    }
});

it('is the ONNX classifier', function () {
    expect($this->classifier)->toBeInstanceOf(OnnxClassifier::class);
})->group('onnx');

it('gives the golden top-3 for each golden image', function (array $sample) {
    if ($sample['blank']) {
        $this->markTestSkipped('Blank images are rejected, see below.');
    }

    $result = $this->classifier->classify(base_path("shared/golden/{$sample['image']}"));

    expect($result->top()->class)->toBe($sample['top3'][0]['class'])
        ->and(array_map(fn ($prediction) => $prediction->class, $result->predictions))->toBe(array_column($sample['top3'], 'class'));

    foreach ($result->predictions as $position => $prediction) {
        expect($prediction->probability)->toEqualWithDelta($sample['top3'][$position]['probability'], 1e-4);
    }
})->with(onnxGoldenSamples())->group('onnx');

it('reports the model as loaded in the health check', function () {
    $this->getJson(route('api.v1.health'))
        ->assertOk()
        ->assertJsonPath('data.model_loaded', true)
        ->assertJsonPath('data.ffi_enabled', true);
})->group('onnx');

it('rejects an image with no handwriting with 422 no_handwriting', function () {
    $this->postJson(route('api.v1.classify'), ['file' => new UploadedFile(base_path('shared/golden/blank.png'), 'blank.png', 'image/png', test: true)])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'no_handwriting');
})->group('onnx');
