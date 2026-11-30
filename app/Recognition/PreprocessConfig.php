<?php

namespace App\Recognition;

use RuntimeException;

/**
 * The parameters of preprocess.json, shared with the Python and JavaScript implementations.
 */
final readonly class PreprocessConfig
{
    /**
     * The preprocess.json version this implementation follows.
     */
    public const int VERSION = 1;

    /**
     * @param  positive-int  $size
     */
    public function __construct(
        public int $size = 64,
        public bool $binarize = true,
        public float $marginRatio = 0.10,
        public float $borderRatio = 0.02,
        public int $polarityThreshold = 128,
        public float $minInkRatio = 0.01,
        public float $minContrast = 64.0,
        public int $maxSide = 1024,
        public float $edgeComponentRatio = 0.10,
    ) {}

    /**
     * Read preprocess.json written by the training pipeline.
     */
    public static function fromFile(string $path): self
    {
        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException("Preprocess config not found at {$path}.");
        }

        /** @var array{version: int, params: array{size: int, binarize: bool, margin_ratio: float, border_ratio: float, polarity_threshold: int, min_ink_ratio: float, min_contrast: float, max_side: int, edge_component_ratio: float}} $json */
        $json = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        if ($json['version'] !== self::VERSION) {
            throw new RuntimeException("Unsupported preprocess.json version {$json['version']}.");
        }

        $params = $json['params'];

        if ($params['size'] < 1) {
            throw new RuntimeException("Invalid input size {$params['size']} in preprocess.json.");
        }

        return new self(
            size: $params['size'],
            binarize: (bool) $params['binarize'],
            marginRatio: (float) $params['margin_ratio'],
            borderRatio: (float) $params['border_ratio'],
            polarityThreshold: (int) $params['polarity_threshold'],
            minInkRatio: (float) $params['min_ink_ratio'],
            minContrast: (float) $params['min_contrast'],
            maxSide: (int) $params['max_side'],
            edgeComponentRatio: (float) $params['edge_component_ratio'],
        );
    }
}
