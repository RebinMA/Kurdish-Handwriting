<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The uploaded file could not be decoded as an image.
 */
class UnreadableImageException extends RuntimeException {}
