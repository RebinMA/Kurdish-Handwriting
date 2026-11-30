<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The image holds no ink to classify (an empty canvas or a blank photo).
 */
class NoHandwritingException extends RuntimeException {}
