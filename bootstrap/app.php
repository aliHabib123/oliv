<?php

use App\Http\Middleware\ResolveCustomerToken;
use App\Http\Middleware\ResolveTenantFromAppKey;
use App\Http\Responses\CustomerError;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\Exceptions\InvalidInputException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Exceptions\RateLimitedException;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;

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
        // The store stopped accepting a signed-in shopper's session: ours goes too.
        $exceptions->render(function (InvalidCustomerTokenException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $token = $request->attributes->get(ResolveCustomerToken::ATTRIBUTE);
            $token?->forceFill(['revoked_at' => now()])->save();

            return CustomerError::make($request, 'token_invalid', 401);
        });

        // /v1/customer/* and /v1/landing-pages/* answer in the customer/v1 error shape.
        $exceptions->render(function (ValidationException $e, Request $request) {
            return $request->is('api/v1/customer/*', 'api/v1/landing-pages/*')
                ? CustomerError::make($request, 'validation_failed', 422, $e->errors())
                : null;
        });

        $exceptions->render(function (CommerceException $e, Request $request) {
            if ($request->is('api/v1/customer/*')) {
                return match (true) {
                    $e instanceof InvalidInputException => CustomerError::invalidInput($request, $e->errors),
                    $e instanceof NotFoundException => CustomerError::make($request, 'not_found', 404),
                    default => CustomerError::make($request, 'store_unavailable', 503),
                };
            }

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
