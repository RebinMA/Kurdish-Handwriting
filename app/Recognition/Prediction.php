<?php

namespace App\Recognition;

final readonly class Prediction
{
    public function __construct(
        public int $index,
        public string $class,
        public string $letter,
        public float $probability,
    ) {}
}
