<?php

namespace App\Http\Resources;

use App\Recognition\ClassificationResult;
use App\Recognition\Prediction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ClassificationResult $resource
 */
class ClassificationResultResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{predictions: list<array{letter: string, class: string, probability: float}>, duration_ms: int, model_version: string, mode: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'predictions' => array_map(fn (Prediction $prediction): array => [
                'letter' => $prediction->letter,
                'class' => $prediction->class,
                'probability' => round($prediction->probability, 6),
            ], $this->resource->predictions),
            'duration_ms' => $this->resource->durationMs,
            'model_version' => $this->resource->modelVersion,
            'mode' => 'server',
        ];
    }

    /**
     * Emit Kurdish letters as readable UTF-8 instead of \u escapes.
     */
    public function jsonOptions(): int
    {
        return JSON_UNESCAPED_UNICODE;
    }
}
