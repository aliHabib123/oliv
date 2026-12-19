<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentGatewayType;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCustomerToken;
use App\Http\Resources\Commerce\CustomerPayload;
use App\Http\Responses\CustomerError;
use App\Models\Cart;
use App\Models\CustomerToken;
use App\Models\KnownCustomer;
use App\Models\ShopifyOrderMapping;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Commerce\Data\CustomerAddress;
use App\Services\Commerce\Data\CustomerSignup;
use App\Services\Commerce\Data\CustomerUpdate;
use App\Services\Commerce\Data\HostedSignInCode;
use App\Services\Commerce\Exceptions\AccountExistsException;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\IdCodec;
use App\Services\Customer\CustomerSessions;
use App\Services\Customer\LoginThrottle;
use App\Services\Customer\Wishlist;
use App\Services\SignIn\InvalidSocialTokenException;
use App\Services\SignIn\OwnSignIn;
use App\Services\SignIn\SocialTokenVerifier;
use App\Services\SignIn\UnverifiedEmailException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Shopper accounts (contracts/customer/v1, card 2.4). The app gets a YottoCode token;
 * the store platform's own session stays on the server (CustomerSessions). Every store
 * call goes through CommerceProvider. Errors use the customer/v1 error shape (see
 * CustomerError and bootstrap/app.php).
 */
class CustomerController extends Controller
{
    public const MAX_ADDRESSES = 100;

    private const EMAIL = ['required', 'string', 'max:254', 'regex:/^[^@\s]+@[^@\s]+\.[^@\s]+$/'];

    private const PHONE = 'regex:/^\+[1-9][0-9]{6,14}$/';

    public function __construct(
        private CustomerSessions $sessions,
        private Wishlist $wishlist,
        private LoginThrottle $logins,
        private IdCodec $ids,
    ) {}

    #[OA\Post(path: '/v1/customer/signup', tags: ['Customer'], summary: 'Create an account and sign in', description: '3 a minute per IP. An email already in use is 422 validation_failed with errors.email.', security: [['XAppKey' => []]])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email', 'password'], properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email'),
        new OA\Property(property: 'password', type: 'string', minLength: 8, maxLength: 40),
        new OA\Property(property: 'first_name', type: 'string'),
        new OA\Property(property: 'last_name', type: 'string'),
        new OA\Property(property: 'phone', type: 'string', description: 'E.164, e.g. +971501234567'),
        new OA\Property(property: 'accepts_marketing', type: 'boolean', default: false),
    ]))]
    #[OA\Response(response: 201, description: 'Signed in', content: new OA\JsonContent(ref: '#/components/schemas/CustomerSession'))]
    #[OA\Response(response: 422, description: 'validation_failed', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 429, description: 'rate_limited', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function signup(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->passwordSignInOffered($request, $tenant);
        $validated = $request->validate([
            'email' => self::EMAIL,
            'password' => 'required|string|min:8|max:40',
            'first_name' => 'sometimes|required|string|max:255',
            'last_name' => 'sometimes|required|string|max:255',
            'phone' => ['sometimes', 'required', 'string', self::PHONE],
            'accepts_marketing' => 'sometimes|boolean',
        ]);

        $email = self::email($validated['email']);
        $provider = $this->provider();

        $provider->signUp(new CustomerSignup(
            email: $email,
            password: $validated['password'],
            firstName: $validated['first_name'] ?? null,
            lastName: $validated['last_name'] ?? null,
            phone: $validated['phone'] ?? null,
            acceptsMarketing: (bool) ($validated['accepts_marketing'] ?? false),
        ));

        $access = $provider->logIn($email, $validated['password']) ?? throw new CommerceException('The new account could not sign in.');

        return $this->session($tenant, $access, 201);
    }

    #[OA\Post(path: '/v1/customer/login', tags: ['Customer'], summary: 'Sign in with email and password', description: '5 a minute per IP and email; 20 failed attempts an hour per email from any IP.', security: [['XAppKey' => []]])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email', 'password'], properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email'),
        new OA\Property(property: 'password', type: 'string'),
    ]))]
    #[OA\Response(response: 200, description: 'Signed in', content: new OA\JsonContent(ref: '#/components/schemas/CustomerSession'))]
    #[OA\Response(response: 401, description: 'invalid_credentials', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 429, description: 'rate_limited', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function login(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $this->passwordSignInOffered($request, $tenant);
        $validated = $request->validate([
            'email' => self::EMAIL,
            'password' => 'required|string|max:255',
        ]);

        $email = self::email($validated['email']);

        if ($wait = $this->logins->loginBlocked($tenant, $email)) {
            return CustomerError::make($request, 'rate_limited', 429, retryAfter: $wait, headers: ['Retry-After' => $wait]);
        }

        $access = $this->provider()->logIn($email, $validated['password']);

        if (! $access) {
            $this->logins->loginFailed($tenant, $email);

            return CustomerError::make($request, 'invalid_credentials', 401);
        }

        return $this->session($tenant, $access);
    }

    #[OA\Post(path: '/v1/customer/token/renew', tags: ['Customer'], summary: 'Swap the token for a new one with a later expiry', description: 'The old token stops working.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\Response(response: 200, description: 'New token', content: new OA\JsonContent(ref: '#/components/schemas/CustomerSession'))]
    #[OA\Response(response: 401, description: 'token_missing or token_invalid', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function renew(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        // Card 8.12: as stored now; another request may have refreshed the store's credentials.
        $token = $this->token($request)->fresh();

        if (! $token || $token->revoked_at !== null || $token->platform_token === null) {
            throw new InvalidCustomerTokenException('The session has ended.');
        }

        $access = $this->provider()->renewCustomerAccess($token->platform_token)
            ?? throw new InvalidCustomerTokenException('The store no longer accepts this session.');

        return $this->session($tenant, $access, replaces: $token);
    }

    #[OA\Post(path: '/v1/customer/logout', tags: ['Customer'], summary: 'Sign out (revokes the token)', description: 'An already invalid token still answers 200. With X-Device-ID, the shopper\'s cart on that device is dropped: the bag starts empty for the next shopper.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\Response(response: 200, description: 'Signed out', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAck'))]
    public function logout(Request $request): JsonResponse
    {
        $this->tenant($request);
        $token = $request->attributes->get(ResolveCustomerToken::ATTRIBUTE);

        if ($token) {
            try {
                $this->provider()->logOut($token->platform_token);
            } catch (CommerceException) {
                // Ours is revoked either way; the store's session expires on its own.
            }

            $this->sessions->revoke($token);

            // Card 8.12: the device's cart carries the shopper's identity; a guest starts a new one.
            if (filled($device = $request->header('X-Device-ID'))) {
                Cart::where('tenant_id', $token->tenant_id)->where('customer_id', $token->customer_id)->where('device_id', $device)->delete();
            }
        }

        return $this->ack($request, 'logged_out');
    }

    #[OA\Get(path: '/v1/customer/sign-in-options', tags: ['Customer'], summary: 'How shoppers sign in to this client\'s app', description: 'method store: open the store\'s own sign-in page (OAuth 2.0 code flow with PKCE, S256) at store.authorization_endpoint with client_id, redirect_uri, scope, response_type=code, state, nonce and the code challenge, then send the code to POST /v1/customer/store-login. method password: email and password (login, signup), plus Google and Apple when social has them (POST /v1/customer/social-login). method none: sign-in isn\'t available yet.', security: [['XAppKey' => []]])]
    #[OA\Response(response: 200, description: 'Sign-in options', content: new OA\JsonContent(ref: '#/components/schemas/CustomerSignInOptions'))]
    public function signInOptions(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $settings = SignInSettings::for($tenant);
        $store = null;

        if ($settings->path() === SignInSettings::PATH_STORE && filled($settings->store_client_id) && filled($settings->store_callback_scheme)) {
            $hosted = $this->provider()->hostedSignIn();
            $store = $hosted === null ? null : [
                'authorization_endpoint' => $hosted->authorizationEndpoint,
                'client_id' => $settings->store_client_id,
                'redirect_uri' => self::storeRedirectUri($settings),
                'scope' => $hosted->scope,
            ];
        }

        $method = match (true) {
            $store !== null => 'store',
            $settings->path() === SignInSettings::PATH_STORE => 'none',
            default => 'password',
        };
        $social = $method === 'password' ? OwnSignIn::offered($settings) : ['google' => null, 'apple' => null];

        return response()->json(['ok' => true, 'method' => $method, 'store' => $store, 'social' => $social]);
    }

    #[OA\Post(path: '/v1/customer/store-login', tags: ['Customer'], summary: 'Sign in with the code from the store\'s own sign-in page', description: 'Only when sign-in-options says method store (else 409 sign_in_not_offered). The server swaps the code for the store\'s tokens, which never reach the app, and answers with the usual session; renew and logout work as for email sign-in. 401 invalid_credentials when the store refuses the code (wrong, used, expired, or another verifier or nonce).', security: [['XAppKey' => []]])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['code', 'code_verifier', 'redirect_uri', 'nonce'], properties: [
        new OA\Property(property: 'code', type: 'string'),
        new OA\Property(property: 'code_verifier', type: 'string', minLength: 43, maxLength: 128),
        new OA\Property(property: 'redirect_uri', type: 'string', description: 'The redirect_uri from sign-in-options, as sent to the sign-in page'),
        new OA\Property(property: 'nonce', type: 'string', description: 'The nonce sent to the sign-in page'),
    ]))]
    #[OA\Response(response: 200, description: 'Signed in', content: new OA\JsonContent(ref: '#/components/schemas/CustomerSession'))]
    #[OA\Response(response: 401, description: 'invalid_credentials', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 409, description: 'sign_in_not_offered', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function storeLogin(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $settings = SignInSettings::for($tenant);

        if ($settings->path() !== SignInSettings::PATH_STORE || blank($settings->store_client_id) || blank($settings->store_callback_scheme)) {
            return CustomerError::make($request, 'sign_in_not_offered', 409);
        }

        $validated = $request->validate([
            'code' => 'required|string|max:2048',
            'code_verifier' => ['required', 'string', 'regex:/^[A-Za-z0-9._~-]{43,128}$/'],
            'redirect_uri' => ['required', 'string', Rule::in([self::storeRedirectUri($settings)])],
            'nonce' => 'required|string|max:255',
        ]);

        $access = $this->provider()->logInWithHostedCode(new HostedSignInCode(
            clientId: $settings->store_client_id,
            code: $validated['code'],
            codeVerifier: $validated['code_verifier'],
            redirectUri: $validated['redirect_uri'],
            nonce: $validated['nonce'],
        ));

        return $access === null
            ? CustomerError::make($request, 'invalid_credentials', 401)
            : $this->session($tenant, $access, signIn: CustomerToken::SIGN_IN_STORE);
    }

    #[OA\Post(path: '/v1/customer/social-login', tags: ['Customer'], summary: 'Sign in with Google or Apple', description: 'Only for a provider that sign-in-options lists in social (else 409 sign_in_not_offered). The server checks the ID token (provider keys, issuer, this app as audience, expiry, nonce) and signs the shopper in as the store customer with that verified email, creating one when there is none. Apple: send the raw nonce (Apple got its SHA-256) and, the first time only, the name Apple gave. 401 invalid_credentials for a token we don\'t accept; 403 email_unverified when the provider did not verify the email.', security: [['XAppKey' => []]])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['provider', 'id_token', 'nonce'], properties: [
        new OA\Property(property: 'provider', type: 'string', enum: ['google', 'apple']),
        new OA\Property(property: 'id_token', type: 'string'),
        new OA\Property(property: 'nonce', type: 'string', description: 'The raw nonce the app generated (Apple got its SHA-256)'),
        new OA\Property(property: 'first_name', type: 'string'),
        new OA\Property(property: 'last_name', type: 'string'),
    ]))]
    #[OA\Response(response: 200, description: 'Signed in', content: new OA\JsonContent(ref: '#/components/schemas/CustomerSession'))]
    #[OA\Response(response: 401, description: 'invalid_credentials', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 403, description: 'email_unverified', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 409, description: 'sign_in_not_offered, or account_exists_sign_in_with_password (an unverified password account has this email: sign in with the password)', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function socialLogin(Request $request, SocialTokenVerifier $verifier): JsonResponse
    {
        $tenant = $this->tenant($request);
        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in([SocialTokenVerifier::GOOGLE, SocialTokenVerifier::APPLE])],
            'id_token' => 'required|string|max:8192',
            'nonce' => 'required|string|max:255',
            'first_name' => 'sometimes|nullable|string|max:255',
            'last_name' => 'sometimes|nullable|string|max:255',
        ]);
        $provider = $validated['provider'];
        $settings = SignInSettings::for($tenant);

        // Card 8.12: our own buttons are for stores without their own sign-in page, once set up.
        if ($settings->path() === SignInSettings::PATH_STORE || OwnSignIn::offered($settings)[$provider] === null) {
            return CustomerError::make($request, 'sign_in_not_offered', 409);
        }

        try {
            $identity = $verifier->verify($tenant, $settings, $provider, $validated['id_token'], $validated['nonce'], $validated['first_name'] ?? null, $validated['last_name'] ?? null);
        } catch (InvalidSocialTokenException $exception) {
            Log::info('Social sign-in refused', ['tenant_id' => $tenant->id, 'provider' => $provider, 'reason' => $exception->reason]);

            return CustomerError::make($request, 'invalid_credentials', 401);
        } catch (UnverifiedEmailException) {
            return CustomerError::make($request, 'email_unverified', 403);
        }

        try {
            $access = $this->provider()->logInWithVerifiedEmail($identity);
        } catch (AccountExistsException) {
            return CustomerError::make($request, 'account_exists_sign_in_with_password', 409);
        }

        return $this->session($tenant, $access, signIn: $provider);
    }

    /**
     * Card 8.12: where Apple's web sign-in (Android) returns, as a form post. Hands the result, or the
     * error when the shopper cancelled, to the client's Android app (Sign in with Apple's
     * `signinwithapple` intent, package from Sign-in options); the app then calls social-login.
     * The client is the one whose Services ID the ID token is for, or, without a token, the one at
     * the start of `state` ("<services id>:<random>", set by the app). The token is checked by
     * social-login, not here. A browser that can't be sent back gets a short page, never JSON.
     */
    #[OA\Post(path: '/v1/customer/social-login/apple/callback', tags: ['Customer'], summary: 'Apple\'s return URL for Sign in with Apple on Android', description: 'Called by Apple (form post), not by the app. Redirects to the Android app with code, id_token, state, user or error; a short HTML page (404) when no client can be found.')]
    #[OA\Response(response: 307, description: 'To the Android app')]
    public function appleCallback(Request $request): RedirectResponse|Response
    {
        $servicesId = self::idTokenAudience((string) $request->input('id_token', ''))
            ?? (is_string($state = $request->input('state')) && str_contains($state, ':') ? strstr($state, ':', true) : null);

        // Services IDs are unique across clients (sign_in_settings index).
        $package = $servicesId === null ? null : SignInSettings::query()
            ->where('apple_enabled', true)
            ->where('apple_services_id', $servicesId)
            ->value('android_package');

        if (! is_string($package) || preg_match(OwnSignIn::ANDROID_PACKAGE, $package) !== 1) {
            return response()->view('sign-in.apple-return', [], 404);
        }

        $query = http_build_query(array_filter($request->only(['code', 'id_token', 'state', 'user', 'error']), 'is_string'));

        return new RedirectResponse("intent://callback?{$query}#Intent;package={$package};scheme=signinwithapple;end", 307);
    }

    /** The `aud` of an ID token, unchecked: only to find whose app to return to. */
    private static function idTokenAudience(string $idToken): ?string
    {
        $parts = explode('.', $idToken);
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true) : null;

        return is_array($claims) && is_string($claims['aud'] ?? null) ? $claims['aud'] : null;
    }

    #[OA\Post(path: '/v1/customer/password/reset', tags: ['Customer'], summary: 'Email the shopper a password reset link', description: 'Same answer whether or not an account exists. 3 an hour per email and IP, 10 an hour per email.', security: [['XAppKey' => []]])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email'], properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email'),
    ]))]
    #[OA\Response(response: 202, description: 'Accepted', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAck'))]
    #[OA\Response(response: 429, description: 'rate_limited', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function passwordReset(Request $request): JsonResponse
    {
        $this->passwordSignInOffered($request, $this->tenant($request));
        $validated = $request->validate(['email' => self::EMAIL]);

        $this->provider()->requestPasswordReset(self::email($validated['email']));

        return $this->ack($request, 'reset_sent', 202);
    }

    #[OA\Get(path: '/v1/customer/profile', tags: ['Customer'], summary: 'The signed-in shopper', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\Response(response: 200, description: 'Profile', content: new OA\JsonContent(ref: '#/components/schemas/CustomerProfile'))]
    #[OA\Response(response: 401, description: 'token_missing or token_invalid', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function profile(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);

        $customer = $this->customer($request);
        KnownCustomer::remember($tenant, $customer);

        return response()->json(['ok' => true, 'customer' => $this->payload($tenant)->customer($customer)]);
    }

    #[OA\Post(path: '/v1/customer/profile/update', tags: ['Customer'], summary: 'Change profile fields (partial)', description: 'Only the keys sent change; phone null removes the phone. A password change needs current_password, revokes every earlier token and returns a new one.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
        new OA\Property(property: 'first_name', type: 'string'),
        new OA\Property(property: 'last_name', type: 'string'),
        new OA\Property(property: 'email', type: 'string', format: 'email'),
        new OA\Property(property: 'phone', type: 'string', nullable: true, description: 'E.164; null removes it'),
        new OA\Property(property: 'accepts_marketing', type: 'boolean'),
        new OA\Property(property: 'password', type: 'string', minLength: 8, maxLength: 40),
        new OA\Property(property: 'current_password', type: 'string'),
    ]))]
    #[OA\Response(response: 200, description: 'Updated profile', content: new OA\JsonContent(ref: '#/components/schemas/CustomerProfile'))]
    #[OA\Response(response: 422, description: 'validation_failed (errors.current_password for a wrong current password)', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 429, description: 'rate_limited: 5 current-password checks a minute per customer', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function updateProfile(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request);
        $validated = $request->validate([
            'first_name' => 'sometimes|required|string|max:255',
            'last_name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', ...self::EMAIL],
            'phone' => ['sometimes', 'nullable', 'string', self::PHONE],
            'accepts_marketing' => 'sometimes|boolean',
            'password' => 'required_with:current_password|string|min:8|max:40',
            'current_password' => 'required_with:password|string|max:255',
        ]);

        if ($validated === []) {
            return CustomerError::invalidInput($request, ['fields' => ['blank']]);
        }

        // Card 8.12: the email and password of a store, Google or Apple sign-in live there.
        if (! $token->usesPassword() && $unsupported = array_intersect_key(['email' => ['not_supported'], 'password' => ['not_supported']], $validated)) {
            return CustomerError::invalidInput($request, $unsupported);
        }

        $provider = $this->provider();
        $password = $validated['password'] ?? null;

        if ($password !== null && $error = $this->checkPassword($request, $tenant, $token, $validated['current_password'])) {
            return $error;
        }

        $result = $provider->updateCustomer($token->platform_token, new CustomerUpdate(
            firstName: $validated['first_name'] ?? null,
            lastName: $validated['last_name'] ?? null,
            email: isset($validated['email']) ? self::email($validated['email']) : null,
            phone: $validated['phone'] ?? null,
            removePhone: array_key_exists('phone', $validated) && $validated['phone'] === null,
            acceptsMarketing: isset($validated['accepts_marketing']) ? (bool) $validated['accepts_marketing'] : null,
            password: $password,
        ));

        $body = ['ok' => true, 'customer' => $this->payload($tenant)->customer($result->customer)];
        KnownCustomer::remember($tenant, $result->customer);

        if ($password !== null) {
            // The store dropped every earlier session; so do we.
            $this->sessions->revokeAll($tenant, $token->customer_id);
            $access = $result->access
                ?? $provider->logIn($result->customer->email, $password)
                ?? throw new InvalidCustomerTokenException('The store did not return a new session.');
            [$newToken, $record] = $this->sessions->issue($tenant, $result->customer->id, $access);
            $body += ['token' => $newToken, 'expires_at' => self::utc($record)];
        }

        return response()->json($body);
    }

    #[OA\Get(path: '/v1/customer/addresses', tags: ['Customer'], summary: 'Saved addresses', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\Response(response: 200, description: 'Addresses, default first', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAddresses'))]
    public function addresses(Request $request): JsonResponse
    {
        $this->tenant($request);

        return $this->addressList($request, $this->provider()->customerAddresses($this->token($request)->platform_token));
    }

    #[OA\Post(path: '/v1/customer/addresses/create', tags: ['Customer'], summary: 'Save a new address', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CustomerAddressInput'))]
    #[OA\Response(response: 201, description: 'Every address, plus address_id', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAddresses'))]
    #[OA\Response(response: 422, description: 'validation_failed (also when 100 are saved: errors.addresses)', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function createAddress(Request $request): JsonResponse
    {
        $this->tenant($request);
        $token = $this->token($request)->platform_token;
        $validated = $request->validate($this->addressRules());
        $provider = $this->provider();

        $current = $provider->customerAddresses($token);

        if (count($current) >= self::MAX_ADDRESSES) {
            return CustomerError::invalidInput($request, ['addresses' => ['limit_reached']]);
        }

        $makeDefault = ($validated['is_default'] ?? false) || ! collect($current)->contains(fn (CustomerAddress $address) => $address->isDefault);
        $id = $provider->createCustomerAddress($token, $this->addressInput($validated), (bool) $makeDefault);

        return $this->addressList($request, $provider->customerAddresses($token), $id, 201);
    }

    #[OA\Post(path: '/v1/customer/addresses/update', tags: ['Customer'], summary: 'Replace a saved address', description: 'Fields left out become null. Use the returned address_id from then on.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(allOf: [
        new OA\Schema(ref: '#/components/schemas/CustomerAddressInput'),
        new OA\Schema(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string')]),
    ]))]
    #[OA\Response(response: 200, description: 'Every address, plus address_id', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAddresses'))]
    #[OA\Response(response: 404, description: 'not_found', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function updateAddress(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request)->platform_token;
        $validated = $request->validate(['id' => 'required|string|max:255', ...$this->addressRules()]);
        $provider = $this->provider();

        $id = $provider->updateCustomerAddress(
            $token,
            $this->ids->decode($tenant->commercePlatform(), $validated['id']),
            $this->addressInput($validated),
            (bool) ($validated['is_default'] ?? false),
        );

        return $this->addressList($request, $provider->customerAddresses($token), $id);
    }

    #[OA\Post(path: '/v1/customer/addresses/delete', tags: ['Customer'], summary: 'Delete a saved address', description: 'Deleting the default makes the newest remaining address the default.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string')]))]
    #[OA\Response(response: 200, description: 'Every remaining address', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAddresses'))]
    #[OA\Response(response: 404, description: 'not_found', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function deleteAddress(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request)->platform_token;
        $validated = $request->validate(['id' => 'required|string|max:255']);
        $provider = $this->provider();

        $provider->deleteCustomerAddress($token, $this->ids->decode($tenant->commercePlatform(), $validated['id']));
        $remaining = $provider->customerAddresses($token);

        // Newest first when none is the default.
        if ($remaining !== [] && ! collect($remaining)->contains(fn (CustomerAddress $address) => $address->isDefault)) {
            $provider->setDefaultCustomerAddress($token, $remaining[0]->id);
            $remaining = $provider->customerAddresses($token);
        }

        return $this->addressList($request, $remaining);
    }

    #[OA\Post(path: '/v1/customer/addresses/set-default', tags: ['Customer'], summary: 'Make a saved address the default', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string')]))]
    #[OA\Response(response: 200, description: 'Every address', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAddresses'))]
    #[OA\Response(response: 404, description: 'not_found', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function setDefaultAddress(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request)->platform_token;
        $validated = $request->validate(['id' => 'required|string|max:255']);
        $provider = $this->provider();

        $provider->setDefaultCustomerAddress($token, $this->ids->decode($tenant->commercePlatform(), $validated['id']));

        return $this->addressList($request, $provider->customerAddresses($token));
    }

    #[OA\Get(path: '/v1/customer/orders', tags: ['Customer'], summary: 'Order history, newest first', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\Parameter(name: 'first', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 20, maximum: 50, minimum: 1))]
    #[OA\Parameter(name: 'after', in: 'query', required: false, description: 'page.end_cursor of the previous page', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'A page of order summaries', content: new OA\JsonContent(ref: '#/components/schemas/CustomerOrders'))]
    public function orders(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request)->platform_token;
        $validated = $request->validate([
            'first' => 'sometimes|integer|min:1|max:50',
            'after' => 'sometimes|nullable|string|max:1024',
        ]);

        $page = $this->provider()->customerOrders($token, (int) ($validated['first'] ?? 20), $validated['after'] ?? null);
        $payload = $this->payload($tenant);

        return response()->json([
            'ok' => true,
            'data' => array_map(fn ($order) => $payload->orderSummary($order), $page->items),
            'page' => ['has_next_page' => $page->hasNextPage, 'end_cursor' => $page->endCursor ?: null],
        ]);
    }

    #[OA\Get(path: '/v1/customer/order', tags: ['Customer'], summary: 'One of the shopper\'s orders', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\Parameter(name: 'id', in: 'query', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'The order', content: new OA\JsonContent(ref: '#/components/schemas/CustomerOrder'))]
    #[OA\Response(response: 404, description: 'not_found: no such order, or not theirs', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function order(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request)->platform_token;
        $validated = $request->validate(['id' => 'required|string|max:255']);

        $order = $this->provider()->customerOrder($token, $this->ids->decode($tenant->commercePlatform(), $validated['id']));

        if (! $order) {
            return CustomerError::make($request, 'not_found', 404);
        }

        $data = $this->payload($tenant)->order($order);
        $data['payment_method'] ??= $this->checkoutPaymentMethod($tenant, $order->id);

        return response()->json(['ok' => true, 'data' => $data]);
    }

    #[OA\Get(path: '/v1/customer/wishlist', tags: ['Customer'], summary: 'Saved product ids, newest first', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\Response(response: 200, description: 'Wishlist', content: new OA\JsonContent(ref: '#/components/schemas/CustomerWishlist'))]
    public function wishlist(Request $request): JsonResponse
    {
        return $this->wishlistResponse($this->tenant($request), $this->token($request));
    }

    #[OA\Post(path: '/v1/customer/wishlist/add', tags: ['Customer'], summary: 'Save products (also merges the guest wishlist after sign-in)', description: 'Ids already saved keep their place; new ones go first in the order sent. Past 500 ids: 422 wishlist_full, nothing saved.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['product_ids'], properties: [
        new OA\Property(property: 'product_ids', type: 'array', items: new OA\Items(type: 'string'), maxItems: 100, minItems: 1),
    ]))]
    #[OA\Response(response: 200, description: 'Wishlist', content: new OA\JsonContent(ref: '#/components/schemas/CustomerWishlist'))]
    #[OA\Response(response: 422, description: 'validation_failed or wishlist_full', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function addToWishlist(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request);

        if (! $this->wishlist->add($tenant, $token->customer_id, $this->productIds($request, $tenant))) {
            return CustomerError::make($request, 'wishlist_full', 422);
        }

        return $this->wishlistResponse($tenant, $token);
    }

    #[OA\Post(path: '/v1/customer/wishlist/remove', tags: ['Customer'], summary: 'Remove products from the wishlist', description: 'Ids that aren\'t saved are ignored.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['product_ids'], properties: [
        new OA\Property(property: 'product_ids', type: 'array', items: new OA\Items(type: 'string'), maxItems: 100, minItems: 1),
    ]))]
    #[OA\Response(response: 200, description: 'Wishlist', content: new OA\JsonContent(ref: '#/components/schemas/CustomerWishlist'))]
    public function removeFromWishlist(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request);

        $this->wishlist->remove($tenant, $token->customer_id, $this->productIds($request, $tenant));

        return $this->wishlistResponse($tenant, $token);
    }

    #[OA\Post(path: '/v1/customer/delete', tags: ['Customer'], summary: 'Delete the account', description: 'Needs the current password when the shopper signed in with email and password (not for the store\'s sign-in, Google or Apple). Asks the store to erase the shopper\'s personal data, deletes their wishlist and signs them out everywhere. The store carries out the erasure later, as its privacy rules allow.', security: [['XAppKey' => []]])]
    #[OA\Parameter(ref: '#/components/parameters/CustomerToken')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
        new OA\Property(property: 'current_password', type: 'string', description: 'Required for email-and-password sessions'),
    ]))]
    #[OA\Response(response: 200, description: 'Requested', content: new OA\JsonContent(ref: '#/components/schemas/CustomerAck'))]
    #[OA\Response(response: 422, description: 'validation_failed (errors.current_password for a wrong password)', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 429, description: 'rate_limited: 5 current-password checks a minute per customer', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 503, description: 'store_unavailable: nothing was deleted, try again', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function delete(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $token = $this->token($request);
        // Card 8.12: only an email-and-password session has a password to confirm.
        $validated = $request->validate(['current_password' => [$token->usesPassword() ? 'required' : 'nullable', 'string', 'max:255']]);
        $provider = $this->provider();

        if ($token->usesPassword() && $error = $this->checkPassword($request, $tenant, $token, $validated['current_password'])) {
            return $error;
        }

        $provider->requestCustomerErasure($token->platform_token);

        try {
            $provider->logOut($token->platform_token);
        } catch (CommerceException) {
            // The store's session expires on its own.
        }

        $this->wishlist->clear($tenant, $token->customer_id);
        $this->sessions->revokeAll($tenant, $token->customer_id);
        KnownCustomer::where('tenant_id', $tenant->id)->where('customer_id', $token->customer_id)->delete();
        // Card 8.12: the shopper's carts carry their identity; the next person on a device starts a new one.
        Cart::where('tenant_id', $tenant->id)->where('customer_id', $token->customer_id)->delete();

        return $this->ack($request, 'deleted');
    }

    /**
     * Confirm the shopper's current password by signing in with it (then ending that extra
     * session). Null when it's right; otherwise the 422 or 429 to answer with.
     */
    private function checkPassword(Request $request, Tenant $tenant, CustomerToken $token, string $password): ?JsonResponse
    {
        $email = $this->customer($request)->email;

        if ($wait = $this->logins->passwordCheck($tenant, $token->customer_id, $email)) {
            return CustomerError::make($request, 'rate_limited', 429, retryAfter: $wait, headers: ['Retry-After' => $wait]);
        }

        $provider = $this->provider();
        $check = $provider->logIn($email, $password);

        if (! $check) {
            $this->logins->loginFailed($tenant, $email);

            return CustomerError::invalidInput($request, ['current_password' => ['invalid']]);
        }

        try {
            $provider->logOut($check->token);
        } catch (CommerceException) {
            // The extra session expires on its own.
        }

        return null;
    }

    /**
     * Issue our token for a fresh platform session and answer with the session payload.
     */
    private function session(Tenant $tenant, CustomerAccess $access, int $status = 200, ?CustomerToken $replaces = null, string $signIn = CustomerToken::SIGN_IN_PASSWORD): JsonResponse
    {
        $customer = $this->provider()->customer($access->token) ?? throw new CommerceException('The store did not return the signed-in customer.');
        [$token, $record] = $this->sessions->issue($tenant, $customer->id, $access, $replaces?->sign_in ?? $signIn);
        KnownCustomer::remember($tenant, $customer);

        if ($replaces) {
            $this->sessions->replace($replaces, $record);
        }

        return response()->json([
            'ok' => true,
            'token' => $token,
            'expires_at' => self::utc($record),
            'sign_in' => $record->sign_in,
            'created' => $status === 201 || $access->created,
            'customer' => $this->payload($tenant)->customer($customer),
        ], $status);
    }

    /**
     * Card 8.12: email and password are how this store's shoppers sign in, unless the store has its
     * own sign-in page (then 409 sign_in_not_offered).
     */
    private function passwordSignInOffered(Request $request, Tenant $tenant): void
    {
        if (SignInSettings::for($tenant)->path() === SignInSettings::PATH_STORE) {
            throw new HttpResponseException(CustomerError::make($request, 'sign_in_not_offered', 409));
        }
    }

    private static function storeRedirectUri(SignInSettings $settings): string
    {
        return $settings->store_callback_scheme.'://callback';
    }

    private function customer(Request $request): Customer
    {
        return $this->provider()->customer($this->token($request)->platform_token)
            ?? throw new InvalidCustomerTokenException('The store no longer accepts this session.');
    }

    /**
     * @param  list<CustomerAddress>  $addresses
     */
    private function addressList(Request $request, array $addresses, ?string $addressId = null, int $status = 200): JsonResponse
    {
        $tenant = $this->tenant($request);
        $body = ['ok' => true, 'data' => $this->payload($tenant)->addresses(array_slice($addresses, 0, self::MAX_ADDRESSES))];

        if ($addressId !== null) {
            $body['address_id'] = $this->ids->encode($tenant->commercePlatform(), $addressId);
        }

        return response()->json($body, $status);
    }

    private function addressRules(): array
    {
        return [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'address1' => 'required|string|max:255',
            'address2' => 'nullable|string|max:255',
            'city' => 'required|string|max:255',
            'province' => 'nullable|string|max:255',
            'province_code' => ['nullable', 'string', 'regex:/^[A-Z0-9]{1,3}$/'],
            'country_code' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'zip' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:32',
            'is_default' => 'sometimes|boolean',
        ];
    }

    private function addressInput(array $validated): AddressInput
    {
        return new AddressInput(
            firstName: $validated['first_name'],
            lastName: $validated['last_name'],
            address1: $validated['address1'],
            city: $validated['city'],
            countryCode: $validated['country_code'],
            address2: $validated['address2'] ?? null,
            province: $validated['province'] ?? null,
            provinceCode: $validated['province_code'] ?? null,
            zip: $validated['zip'] ?? null,
            phone: $validated['phone'] ?? null,
        );
    }

    /**
     * @return list<string>
     */
    private function productIds(Request $request, Tenant $tenant): array
    {
        $validated = $request->validate([
            'product_ids' => 'required|array|min:1|max:100',
            'product_ids.*' => 'required|string|distinct|max:255',
        ]);

        return array_map(fn (string $id) => $this->ids->decode($tenant->commercePlatform(), $id), array_values($validated['product_ids']));
    }

    private function wishlistResponse(Tenant $tenant, CustomerToken $token): JsonResponse
    {
        return response()->json($this->ids->encodeArray($tenant->commercePlatform(), [
            'ok' => true,
            'product_ids' => $this->wishlist->productIds($tenant, $token->customer_id),
        ]));
    }

    /**
     * Orders paid through the app's own checkout are marked paid in the store without a
     * named method; the PSP the shopper used is known from the checkout session.
     */
    private function checkoutPaymentMethod(Tenant $tenant, string $orderId): ?string
    {
        $psp = ShopifyOrderMapping::query()
            ->where('tenant_id', $tenant->id)
            ->where('shopify_order_id', $orderId)
            ->first()?->checkoutSession?->psp_type;

        return $psp ? PaymentGatewayType::tryFrom($psp === 'aps' ? 'amazon_payment_services' : $psp)?->getLabel() : null;
    }

    private function ack(Request $request, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['ok' => true, 'message' => __("customer.messages.{$message}", [], CustomerError::locale($request))], $status);
    }

    private function tenant(Request $request): Tenant
    {
        return $request->attributes->get('tenant')
            ?? throw new HttpResponseException(CustomerError::make($request, 'client_not_found', 404));
    }

    private function token(Request $request): CustomerToken
    {
        return $request->attributes->get(ResolveCustomerToken::ATTRIBUTE)
            ?? throw new HttpResponseException(CustomerError::make($request, 'token_missing', 401));
    }

    private function provider(): CommerceProvider
    {
        return app(CommerceProvider::class);
    }

    private function payload(Tenant $tenant): CustomerPayload
    {
        return new CustomerPayload($this->ids, $tenant->commercePlatform());
    }

    private static function email(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private static function utc(CustomerToken $record): string
    {
        return $record->expires_at->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
