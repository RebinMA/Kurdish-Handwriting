<?php

namespace App\Recognition;

use RuntimeException;

/**
 * The 35 class labels from labels.json, in model output order.
 */
final readonly class Labels
{
    /**
     * @param  list<array{class: string, index: int, letter: string, name: string}>  $entries
     */
    public function __construct(public array $entries) {}

    public static function fromFile(string $path): self
    {
        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException("Labels not found at {$path}.");
        }

        /** @var list<array{class: string, index: int, letter: string, name: string}> $entries */
        $entries = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        foreach ($entries as $position => $entry) {
            if ($entry['index'] !== $position) {
                throw new RuntimeException("labels.json entry {$position} has index {$entry['index']}.");
            }
        }

        return new self($entries);
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * Softmax the logits and return the top k predictions, most probable first.
     *
     * @param  list<float>  $logits
     * @return list<Prediction>
     */
    public function topPredictions(array $logits, int $topK): array
    {
        if (count($logits) !== $this->count()) {
            throw new RuntimeException('Expected '.$this->count().' logits, got '.count($logits).'.');
        }

        $probabilities = self::softmax($logits);
        $order = array_keys($probabilities);
        usort($order, fn (int $a, int $b): int => [$probabilities[$b], $a] <=> [$probabilities[$a], $b]);

        return array_map(fn (int $index): Prediction => new Prediction(
            index: $index,
            class: $this->entries[$index]['class'],
            letter: $this->entries[$index]['letter'],
            probability: $probabilities[$index],
        ), array_slice($order, 0, $topK));
    }

    /**
     * Numerically stable softmax.
     *
     * @param  list<float>  $logits
     * @return list<float>
     */
    public static function softmax(array $logits): array
    {
        if ($logits === []) {
            return [];
        }

        $max = max($logits);
        $exponentials = array_map(fn (float $logit): float => exp($logit - $max), $logits);
        $sum = array_sum($exponentials);

        return array_map(fn (float $value): float => $value / $sum, $exponentials);
    }
}
