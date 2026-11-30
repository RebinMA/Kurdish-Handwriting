<?php

namespace App\Contracts;

use App\Exceptions\ClassificationFailedException;
use App\Exceptions\NoHandwritingException;
use App\Exceptions\UnreadableImageException;
use App\Recognition\ClassificationResult;

interface CharacterClassifier
{
    /**
     * Classify the handwritten character in the image at the given path.
     *
     * @param  int<1, 35>  $topK
     *
     * @throws UnreadableImageException
     * @throws NoHandwritingException
     * @throws ClassificationFailedException
     */
    public function classify(string $imagePath, int $topK = 3): ClassificationResult;

    /**
     * Whether the model is loaded and ready to classify.
     */
    public function isReady(): bool;
}
