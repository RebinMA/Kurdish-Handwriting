<?php

namespace App\Recognition;

use App\Contracts\CharacterClassifier;
use App\Exceptions\UnreadableImageException;

/**
 * An in-memory classifier for tests: fixed logits through the real softmax and top-k.
 */
final class FakeClassifier implements CharacterClassifier
{
    /**
     * The image paths passed to classify().
     *
     * @var list<string>
     */
    public array $classified = [];

    /**
     * @param  list<float>  $logits
     */
    public function __construct(
        private readonly Labels $labels,
        private array $logits = [],
        private bool $ready = true,
    ) {
        if ($this->logits === []) {
            // Class 03 (ب) most likely, then 05 (ت), then 04 (پ).
            $this->logits = array_map(fn (int $index): float => match ($index) {
                2 => 5.0,
                4 => 3.0,
                3 => 2.0,
                default => 0.0,
            }, range(0, $labels->count() - 1));
        }
    }

    public function classify(string $imagePath, int $topK = 3): ClassificationResult
    {
        if (@getimagesize($imagePath) === false) {
            throw new UnreadableImageException('The file is not a readable image.');
        }

        $this->classified[] = $imagePath;

        return new ClassificationResult($this->labels->topPredictions($this->logits, $topK), 1, 'fake');
    }

    public function isReady(): bool
    {
        return $this->ready;
    }

    public function notReady(): self
    {
        $this->ready = false;

        return $this;
    }
}
