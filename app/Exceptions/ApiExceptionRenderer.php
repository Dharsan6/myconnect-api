<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class ApiExceptionRenderer
{
    public static function render(Throwable $exception): JsonResponse
    {
        if ($exception instanceof DispositionRequired) {
            return self::errorResponse(
                status: 409,
                code: 'DISPOSITION_REQUIRED',
                message: $exception->getMessage(),
                details: ['pending_call_id' => $exception->pendingCallId],
            );
        }

        if ($exception instanceof EmployeeBusy) {
            return self::errorResponse(
                status: 409,
                code: 'EMPLOYEE_BUSY',
                message: $exception->getMessage(),
            );
        }

        if ($exception instanceof ValidationException) {
            return self::errorResponse(
                status: $exception->status,
                code: 'VALIDATION_FAILED',
                message: 'The given data was invalid.',
                details: ['fields' => $exception->errors()],
            );
        }

        if ($exception instanceof AuthenticationException) {
            return self::errorResponse(
                status: 401,
                code: 'UNAUTHENTICATED',
                message: $exception->getMessage() !== '' ? $exception->getMessage() : 'Unauthenticated.',
            );
        }

        if ($exception instanceof ThrottleRequestsException) {
            return self::errorResponse(
                status: 429,
                code: 'RATE_LIMITED',
                message: 'Too many attempts. Please try again later.',
                headers: $exception->getHeaders(),
            );
        }

        if ($exception instanceof AuthorizationException || $exception instanceof AccessDeniedHttpException) {
            return self::errorResponse(
                status: 403,
                code: 'FORBIDDEN',
                message: 'This action is unauthorized.',
            );
        }

        if ($exception instanceof ModelNotFoundException || $exception instanceof NotFoundHttpException) {
            return self::errorResponse(
                status: 404,
                code: 'NOT_FOUND',
                message: 'Resource not found.',
            );
        }

        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();

            return match ($status) {
                401 => self::errorResponse(401, 'UNAUTHENTICATED', 'Unauthenticated.', headers: $exception->getHeaders()),
                403 => self::errorResponse(403, 'FORBIDDEN', 'This action is unauthorized.', headers: $exception->getHeaders()),
                404 => self::errorResponse(404, 'NOT_FOUND', 'Resource not found.', headers: $exception->getHeaders()),
                429 => self::errorResponse(429, 'RATE_LIMITED', 'Too many attempts. Please try again later.', headers: $exception->getHeaders()),
                default => self::errorResponse($status >= 500 ? 500 : $status, 'SERVER_ERROR', 'An unexpected server error occurred.', headers: $exception->getHeaders()),
            };
        }

        return self::errorResponse(
            status: 500,
            code: 'SERVER_ERROR',
            message: 'An unexpected server error occurred.',
        );
    }

    /**
     * @param  array<string, mixed>|null  $details
     * @param  array<string, string>  $headers
     */
    private static function errorResponse(
        int $status,
        string $code,
        string $message,
        ?array $details = null,
        array $headers = [],
    ): JsonResponse {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($details !== null) {
            $error['details'] = $details;
        }

        return response()->json(['error' => $error], $status, $headers);
    }
}
