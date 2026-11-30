<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One image of a handwritten character, used by both the API and the demo.
 */
class ClassifyImageRequest extends FormRequest
{
    /**
     * Image types accepted, checked against the file contents.
     *
     * @var list<string>
     */
    public const array IMAGE_TYPES = ['png', 'jpg', 'jpeg', 'webp'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:'.implode(',', self::IMAGE_TYPES), 'max:'.(int) config('hcr.max_upload_kb')],
            'top_k' => ['sometimes', 'integer', 'between:1,5'],
        ];
    }

    /**
     * How many predictions to return, 3 by default.
     *
     * @return int<1, 5>
     */
    public function topK(): int
    {
        /** @var int<1, 5> */
        return $this->integer('top_k', 3);
    }
}
