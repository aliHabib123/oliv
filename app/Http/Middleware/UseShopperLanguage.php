<?php

namespace App\Http\Middleware;

use App\Http\Responses\CustomerError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validation and other messages in the shopper's language (Accept-Language en|ar).
 */
class UseShopperLanguage
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(CustomerError::locale($request));

        return $next($request);
    }
}
