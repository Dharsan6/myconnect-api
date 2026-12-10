<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\AssignRequestContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware([])->group(base_path('routes/webhooks.php'));
            Route::middleware('api')->group(base_path('routes/internal.php'));
        },
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxiesEnv = env('APP_TRUSTED_PROXIES');
        $trustedProxies = is_string($trustedProxiesEnv) && trim($trustedProxiesEnv) !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $trustedProxiesEnv))))
            : null;

        if ($trustedProxies !== null) {
            $middleware->trustProxies(at: $trustedProxies);
        }

        $middleware->append(AssignRequestContext::class);

        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*', 'internal/*', 'broadcasting/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'internal/*', 'broadcasting/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($request->is('api/*', 'internal/*', 'broadcasting/*') || $request->expectsJson()) {
                return ApiExceptionRenderer::render($exception);
            }

            return null;
        });
    })->create();
