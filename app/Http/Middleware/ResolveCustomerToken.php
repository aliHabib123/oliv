<?php

namespace App\Http\Middleware;

use App\Http\Responses\CustomerError;
use App\Services\Customer\CustomerSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves X-Customer-Token (a token YottoCode issued, card 2.4) to the client's
 * CustomerToken record, set as the `customer_token` request attribute. Tokens are
 * looked up within the request's client only.
 *
 * Modes: default (customer routes): missing is 401 token_missing, unknown/expired/revoked
 * is 401 token_invalid. `optional` (cart, checkout): missing is a guest, invalid is still
 * 401. `lenient` (logout): missing is 401, invalid passes without a record.
 * `ignore_invalid` (checkout after payment): missing or invalid passes without a record.
 */
class ResolveCustomerToken
{
    public const ATTRIBUTE = 'customer_token';

    public const HEADER = 'X-Customer-Token';

    public const OPTIONAL = 'optional';

    public const LENIENT = 'lenient';

    public const IGNORE_INVALID = 'ignore_invalid';

    public function __construct(private CustomerSessions $sessions) {}

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $tenant = $request->attributes->get('tenant');
        $token = $request->header(self::HEADER);

        $guestAllowed = in_array($mode, [self::OPTIONAL, self::IGNORE_INVALID], true);

        if (! $tenant) {
            return $guestAllowed ? $next($request) : CustomerError::make($request, 'client_not_found', 404);
        }

        if (! is_string($token) || $token === '') {
            return $guestAllowed ? $next($request) : CustomerError::make($request, 'token_missing', 401);
        }

        $record = $this->sessions->find($tenant, $token);

        if (! $record && ! in_array($mode, [self::LENIENT, self::IGNORE_INVALID], true)) {
            return CustomerError::make($request, 'token_invalid', 401);
        }

        $request->attributes->set(self::ATTRIBUTE, $record);

        return $next($request);
    }
}
