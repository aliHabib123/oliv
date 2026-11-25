<?php

use App\Http\Middleware\ResolveTenantFromAppKey;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Exceptions\RateLimitedException;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Rate limits count per resolved client, so the client must be known before throttling.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: ResolveTenantFromAppKey::class);

        $middleware->validateCsrfTokens(except: [
            '/webhooks/stripe',
            'api/webhooks/tabby',
            'api/webhooks/tamara',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (CommerceException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = match (true) {
                $e instanceof NotFoundException => 404,
                $e instanceof UnsupportedFeatureException => 422,
                $e instanceof RateLimitedException => 429,
                $e instanceof UnavailableException => 503,
                default => 502,
            };

            return response()->json(['ok' => false, 'error' => $e->getMessage()], $status);
        });
    })->create();
