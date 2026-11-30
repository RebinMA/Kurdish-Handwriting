<?php

namespace App\Recognition;

/**
 * A preprocessed image as exact integer totals: value = total / denominator.
 */
final readonly class PreprocessedImage
{
    /**
     * @param  list<int>  $totals  Row-major, size x size.
     * @param  positive-int  $size
     */
    public function __construct(
        public array $totals,
        public int $denominator,
        public int $size,
        public bool $blank,
        public bool $inverted,
    ) {}

    /**
     * @param  positive-int  $size
     */
    public static function blank(int $size, bool $inverted): self
    {
        return new self(array_fill(0, $size * $size, 1), 1, $size, true, $inverted);
    }

    /**
     * Model input values in [0, 1], row-major: dark ink near 0, background near 1.
     *
     * @return list<float>
     */
    public function values(): array
    {
        return array_map(fn (int $total): float => $total / $this->denominator, $this->totals);
    }

    /**
     * The model input as a nested [1][size][size][1] array.
     *
     * @return list<list<list<list<float>>>>
     */
    public function tensor(): array
    {
        $rows = array_chunk(array_map(fn (float $value): array => [$value], $this->values()), $this->size);

        return [$rows];
    }

    /**
     * SHA-256 of the little-endian float32 values rounded half up to 4 decimals.
     */
    public function checksum(): string
    {
        $denominator = 2 * $this->denominator;
        $bytes = '';

        foreach ($this->totals as $total) {
            $bytes .= pack('g', intdiv(2 * $total * 10000 + $this->denominator, $denominator) / 10000);
        }

        return hash('sha256', $bytes);
    }
}
