<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureHcrApiIsEnabled
{
    /**
     * Hide the whole API (as 404) unless HCR_API_ENABLED is on.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('hcr.api_enabled'), 404);

        return $next($request);
    }
}
