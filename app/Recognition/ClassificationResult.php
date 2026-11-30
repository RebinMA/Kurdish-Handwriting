<?php

namespace App\Recognition;

final readonly class ClassificationResult
{
    /**
     * @param  list<Prediction>  $predictions  Most probable first.
     */
    public function __construct(
        public array $predictions,
        public int $durationMs,
        public string $modelVersion,
    ) {}

    public function top(): Prediction
    {
        return $this->predictions[0];
    }
}
