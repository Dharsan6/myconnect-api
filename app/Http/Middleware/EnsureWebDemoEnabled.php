<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts internal demonstration routes to explicitly enabled local/testing environments.
 */
class EnsureWebDemoEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment(['local', 'testing']) || ! (bool) config('myconnect.web_demo_enabled', false)) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => 'The requested resource was not found.',
                ],
            ], 404);
        }

        return $next($request);
    }
}
