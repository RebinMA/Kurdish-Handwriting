<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders every API and demo error as { "error": { "code", "message", "details"? } }.
 */
class ApiExceptionRenderer
{
    /**
     * Whether a request gets the JSON error envelope.
     */
    public static function appliesTo(Request $request): bool
    {
        return $request->is('api/*') || $request->is('demo/*');
    }

    public function __invoke(Throwable $exception, Request $request): ?JsonResponse
    {
        if (! self::appliesTo($request)) {
            return null;
        }

        return match (true) {
            $exception instanceof ValidationException => $this->validation($exception, $request),
            $exception instanceof UnreadableImageException => $this->error(422, 'unreadable_image', $exception->getMessage()),
            $exception instanceof NoHandwritingException => $this->error(422, 'no_handwriting', $exception->getMessage()),
            $exception instanceof ClassificationFailedException => $this->error(503, 'classification_failed', $exception->getMessage()),
            $exception instanceof HttpExceptionInterface => $this->http($exception),
            default => $this->error(500, 'server_error', 'Server error.'),
        };
    }

    private function validation(ValidationException $exception, Request $request): JsonResponse
    {
        if ($this->isUploadTooLarge($exception, $request)) {
            return $this->error(413, 'file_too_large', 'The file is too large.', $exception->errors());
        }

        return $this->error(422, 'validation_failed', $exception->getMessage(), $exception->errors());
    }

    /**
     * An upload over the size rule, or over PHP's own upload_max_filesize.
     */
    private function isUploadTooLarge(ValidationException $exception, Request $request): bool
    {
        if (isset($exception->validator->failed()['file']['Max'])) {
            return true;
        }

        $file = $request->file('file');

        return $file instanceof UploadedFile
            && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    }

    private function http(HttpExceptionInterface $exception): JsonResponse
    {
        $status = $exception->getStatusCode();

        [$code, $message] = match ($status) {
            403 => ['forbidden', 'This action is not allowed.'],
            404 => ['not_found', 'Not found.'],
            405 => ['method_not_allowed', 'Method not allowed.'],
            413 => ['file_too_large', 'The file is too large.'],
            419 => ['csrf_mismatch', 'The page expired. Please reload and try again.'],
            429 => ['rate_limited', 'Too many requests. Please slow down.'],
            503 => ['unavailable', 'Service unavailable.'],
            default => [$status >= 500 ? 'server_error' : 'http_error', $status >= 500 ? 'Server error.' : 'Request failed.'],
        };

        return $this->error($status, $code, $message)->withHeaders($exception->getHeaders());
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    private function error(int $status, string $code, string $message, ?array $details = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];

        if ($details !== null) {
            $error['details'] = $details;
        }

        return new JsonResponse(['error' => $error], $status);
    }
}
