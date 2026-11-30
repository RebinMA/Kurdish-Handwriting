<?php

namespace App\Recognition;

use App\Contracts\CharacterClassifier;
use App\Exceptions\ClassificationFailedException;
use App\Exceptions\NoHandwritingException;
use OnnxRuntime\FFI as OnnxRuntimeFfi;
use OnnxRuntime\Model;
use Throwable;

/**
 * Runs khcr-v2.onnx with ONNX Runtime through PHP FFI. Bound as a singleton,
 * so the model is loaded once per process, on first use.
 */
final class OnnxClassifier implements CharacterClassifier
{
    private ?Model $model = null;

    public function __construct(
        private readonly string $modelPath,
        private readonly Labels $labels,
        private readonly Preprocessor $preprocessor,
        private readonly string $modelVersion,
        private readonly ?string $libraryPath = null,
    ) {}

    public function classify(string $imagePath, int $topK = 3): ClassificationResult
    {
        $started = hrtime(true);
        $input = $this->preprocessor->process($imagePath);

        if ($input->blank) {
            throw new NoHandwritingException('No handwriting was found in the image.');
        }

        $model = $this->model();

        try {
            $outputs = $model->predict(['input' => $input->tensor()], outputNames: ['logits']);
        } catch (Throwable $exception) {
            throw new ClassificationFailedException('The model could not be run.', previous: $exception);
        }

        /** @var array{logits: list<list<float>>} $outputs */
        $logits = $outputs['logits'][0];

        return new ClassificationResult(
            predictions: $this->labels->topPredictions($logits, $topK),
            durationMs: (int) round((hrtime(true) - $started) / 1e6),
            modelVersion: $this->modelVersion,
        );
    }

    public function isReady(): bool
    {
        try {
            $this->model();

            return true;
        } catch (ClassificationFailedException) {
            return false;
        }
    }

    /**
     * Microsoft's macOS build (the onnxruntime Python wheel) starts telemetry through
     * Apple's Network framework when the environment is created, which crashes or
     * deadlocks in a forked PHP-FPM worker. The CLI and Linux are not affected.
     */
    public static function hangsUnderFpm(?string $libraryPath, string $osFamily, string $sapi): bool
    {
        return $osFamily === 'Darwin'
            && $sapi === 'fpm-fcgi'
            && $libraryPath !== null
            && str_contains($libraryPath, 'onnxruntime/capi/');
    }

    /**
     * @throws ClassificationFailedException
     */
    private function model(): Model
    {
        if ($this->model instanceof Model) {
            return $this->model;
        }

        if (! is_file($this->modelPath)) {
            throw new ClassificationFailedException('The model file is missing.');
        }

        if (! extension_loaded('ffi')) {
            throw new ClassificationFailedException('The PHP FFI extension is not loaded.');
        }

        if (self::hangsUnderFpm($this->libraryPath, PHP_OS_FAMILY, PHP_SAPI)) {
            throw new ClassificationFailedException(
                'The ONNX Runtime library from the Python wheel hangs or crashes in PHP-FPM workers on macOS. '
                .'Install Homebrew\'s build (brew install onnxruntime) and set HCR_ONNXRUNTIME_LIB=/opt/homebrew/opt/onnxruntime/lib/libonnxruntime.dylib.',
            );
        }

        if ($this->libraryPath !== null) {
            OnnxRuntimeFfi::$lib = $this->libraryPath;
        }

        try {
            return $this->model = new Model($this->modelPath);
        } catch (Throwable $exception) {
            throw new ClassificationFailedException('The model could not be loaded: '.$exception->getMessage(), previous: $exception);
        }
    }
}
