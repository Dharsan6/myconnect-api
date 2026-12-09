<?php

namespace App\Http\Middleware;

use App\Services\Telephony\PlivoV3SignatureValidator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates incoming Plivo webhook requests using Plivo V3 HMAC-SHA256 signatures.
 */
class VerifyPlivoSignature
{
    public function __construct(
        private readonly PlivoV3SignatureValidator $validator,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->validator->verifyRequest($request)) {
            Log::warning('Rejected unauthenticated Plivo webhook request', [
                'path' => $request->path(),
                'method' => $request->getMethod(),
            ]);

            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'Invalid webhook signature.',
                ],
            ], 403);
        }

        return $next($request);
    }
}
