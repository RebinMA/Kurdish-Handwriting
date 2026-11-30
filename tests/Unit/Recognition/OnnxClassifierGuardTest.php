<?php

use App\Recognition\OnnxClassifier;

$wheel = '/app/training/.venv/lib/python3.12/site-packages/onnxruntime/capi/libonnxruntime.1.32.0.dylib';

it('refuses the wheel library only under PHP-FPM on macOS', function (?string $library, string $os, string $sapi, bool $refused) {
    expect(OnnxClassifier::hangsUnderFpm($library, $os, $sapi))->toBe($refused);
})->with([
    'wheel, macOS, FPM' => [$wheel, 'Darwin', 'fpm-fcgi', true],
    'wheel, macOS, CLI' => [$wheel, 'Darwin', 'cli', false],
    'wheel, macOS, built-in server' => [$wheel, 'Darwin', 'cli-server', false],
    'wheel, Linux, FPM' => [$wheel, 'Linux', 'fpm-fcgi', false],
    'Homebrew, macOS, FPM' => ['/opt/homebrew/opt/onnxruntime/lib/libonnxruntime.dylib', 'Darwin', 'fpm-fcgi', false],
    'package default, macOS, FPM' => [null, 'Darwin', 'fpm-fcgi', false],
]);
