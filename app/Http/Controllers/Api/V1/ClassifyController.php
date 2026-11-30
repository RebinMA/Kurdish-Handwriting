<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\CharacterClassifier;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClassifyImageRequest;
use App\Http\Resources\ClassificationResultResource;
use Illuminate\Routing\Attributes\Controllers\Middleware;

#[Middleware('throttle:hcr-api')]
class ClassifyController extends Controller
{
    /**
     * Classify one uploaded image. The upload is PHP's temp file, removed after the request.
     */
    public function store(ClassifyImageRequest $request, CharacterClassifier $classifier): ClassificationResultResource
    {
        return new ClassificationResultResource(
            $classifier->classify((string) $request->file('file')?->getRealPath(), $request->topK()),
        );
    }
}
