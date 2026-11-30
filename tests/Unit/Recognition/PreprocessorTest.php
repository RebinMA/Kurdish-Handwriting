<?php

use App\Exceptions\UnreadableImageException;
use App\Recognition\PreprocessConfig;
use App\Recognition\Preprocessor;

/**
 * Read a little-endian float32 .npy file written by numpy.
 *
 * @return list<float>
 */
function readNpyFloat32(string $path): array
{
    $bytes = (string) file_get_contents($path);
    $headerLength = unpack('v', substr($bytes, 8, 2))[1];

    return array_values(unpack('g*', substr($bytes, 10 + $headerLength)));
}

/**
 * @return array<string, array{array<string, mixed>}>
 */
function goldenSamples(): array
{
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/shared/golden/manifest.json'), true);

    return collect($manifest['samples'])->mapWithKeys(fn (array $sample): array => [$sample['name'] => [$sample]])->all();
}

beforeEach(function () {
    $this->golden = dirname(__DIR__, 3).'/shared/golden';
    $this->preprocessor = new Preprocessor(PreprocessConfig::fromFile(dirname(__DIR__, 3).'/public/models/preprocess.json'));
});

it('matches the Python golden checksum', function (array $sample) {
    $result = $this->preprocessor->process("{$this->golden}/{$sample['image']}");

    $expected = readNpyFloat32("{$this->golden}/{$sample['array']}");
    $maxDifference = max(array_map(fn (float $a, float $b): float => abs($a - $b), $result->values(), $expected));

    expect($result->blank)->toBe($sample['blank'])
        ->and($result->inverted)->toBe($sample['inverted'])
        ->and($maxDifference)->toBeLessThan(1e-6)
        ->and($result->checksum())->toBe($sample['sha256']);
})->with(goldenSamples());

it('produces a size x size tensor in [0, 1]', function () {
    $result = $this->preprocessor->process("{$this->golden}/drawn-canvas.png");
    $size = $result->size;
    $tensor = $result->tensor();

    expect($tensor)->toHaveCount(1)
        ->and($tensor[0])->toHaveCount($size)
        ->and($tensor[0][0])->toHaveCount($size)
        ->and($tensor[0][0][0])->toHaveCount(1)
        ->and(min($result->values()))->toBeGreaterThanOrEqual(0.0)
        ->and(max($result->values()))->toBeLessThanOrEqual(1.0);
});

it('rejects a file that is not an image', function () {
    $path = tempnam(sys_get_temp_dir(), 'khcr');
    file_put_contents($path, 'not an image');

    try {
        $this->preprocessor->process($path);
    } finally {
        unlink($path);
    }
})->throws(UnreadableImageException::class);
