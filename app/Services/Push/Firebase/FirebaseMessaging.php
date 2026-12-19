<?php

namespace App\Services\Push\Firebase;

use App\Models\DeviceToken;
use App\Models\Tenant;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Sends pushes through Firebase Cloud Messaging HTTP v1 with each client's own service
 * account (card 3.20). FCM v1 takes one device per request, so tokens are sent CONCURRENCY at
 * a time; tokens FCM reports as gone or invalid are removed from the client's devices.
 *
 * google/auth signs the service account's JWT and exchanges it for an access token; the HTTP
 * calls go through Laravel's client. The token is cached per client (encrypted) until shortly
 * before it expires.
 */
class FirebaseMessaging
{
    public const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public const SEND_URL = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';

    /** Requests in flight at once. */
    public const CONCURRENCY = 50;

    /** Seconds per FCM or Google token request (connecting included). */
    public const HTTP_TIMEOUT = 10;

    public const CONNECT_TIMEOUT = 5;

    /** Keys FCM rejects in a message's data. */
    private const RESERVED_DATA_KEYS = ['from', 'notification', 'message_type'];

    /**
     * Sends one notification to each token. The result counts devices FCM accepted (`sent`)
     * and refused (`failed`); `removed` lists the tokens deleted as no longer valid; `error`
     * is the first error, preferring one that isn't about a single device. $analyticsLabel tags
     * the messages for Firebase's own reports (Messaging reports in the Firebase console and the
     * FCM delivery data), which is where deliveries and opens are counted (card 8.10).
     *
     * @param  list<string>  $tokens
     * @return array{sent: int, failed: int, removed: list<string>, error: ?string}
     *
     * @throws FirebaseNotConfigured
     */
    public function send(Tenant $tenant, array $tokens, string $title, string $body, ?array $data = null, ?string $analyticsLabel = null): array
    {
        $account = $this->serviceAccount($tenant);
        $url = sprintf(self::SEND_URL, rawurlencode($account['project_id']));
        $result = ['sent' => 0, 'failed' => 0, 'removed' => [], 'error' => null];

        try {
            $accessToken = $this->accessToken($tenant, $account);
        } catch (FirebaseException $e) {
            Log::warning('FCM: no access token', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);

            return array_replace($result, ['failed' => count($tokens), 'error' => $e->getMessage()]);
        }

        $data = self::dataPayload($data);
        $deviceError = null;

        foreach (array_chunk($tokens, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $token) => $pool->withToken($accessToken)->timeout(self::HTTP_TIMEOUT)->connectTimeout(self::CONNECT_TIMEOUT)->post($url, self::message($token, $title, $body, $data, $analyticsLabel)),
                $chunk,
            ));

            foreach ($chunk as $i => $token) {
                $response = $responses[$i] ?? null;

                if ($response instanceof Response && $response->successful()) {
                    $result['sent']++;

                    continue;
                }

                $result['failed']++;

                if (! $response instanceof Response) {
                    $result['error'] ??= 'Firebase could not be reached'.($response instanceof Throwable ? ': '.$response->getMessage() : '');

                    continue;
                }

                if (self::isInvalidToken($response)) {
                    $result['removed'][] = $token;
                    $deviceError ??= self::errorText($response).' (device removed)';

                    continue;
                }

                if ($response->status() === 401) {
                    Cache::forget(self::tokenCacheKey($tenant->id, $account));
                }

                $result['error'] ??= self::errorText($response);
            }
        }

        if ($result['removed'] !== []) {
            DeviceToken::where('tenant_id', $tenant->id)->whereIn('push_token', $result['removed'])->delete();
        }

        $result['error'] ??= $deviceError;

        if ($result['failed'] > 0) {
            Log::warning('FCM: some devices failed', [
                'tenant_id' => $tenant->id,
                'sent' => $result['sent'],
                'failed' => $result['failed'],
                'removed' => count($result['removed']),
                'error' => $result['error'],
            ]);
        }

        return $result;
    }

    /**
     * @throws FirebaseNotConfigured
     */
    public function serviceAccount(Tenant $tenant): array
    {
        if (! $tenant->hasFirebase()) {
            Log::warning('Push refused: the client has no Firebase server key', ['tenant_id' => $tenant->id]);

            throw new FirebaseNotConfigured;
        }

        return $tenant->firebase_service_account;
    }

    /**
     * @throws FirebaseException
     */
    public function accessToken(Tenant $tenant, array $account): string
    {
        $key = self::tokenCacheKey($tenant->id, $account);

        if (is_string($cached = Cache::get($key))) {
            try {
                return Crypt::decryptString($cached);
            } catch (Throwable) {
                Cache::forget($key);
            }
        }

        // Google's token endpoint only: the key file's own token_uri is never called.
        $credentials = new ServiceAccountCredentials(self::SCOPE, ['token_uri' => self::TOKEN_URI] + $account);

        try {
            $token = $credentials->fetchAuthToken(fn (RequestInterface $request): ResponseInterface => self::oauthRequest($request));
        } catch (FirebaseException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new FirebaseException('The Firebase server key could not be used: '.$e->getMessage(), previous: $e);
        }

        if (! is_string($token['access_token'] ?? null)) {
            throw new FirebaseException('Google returned no access token for the Firebase server key.');
        }

        $ttl = (int) ($token['expires_in'] ?? 3600) - 300;

        if ($ttl > 0) {
            Cache::put($key, Crypt::encryptString($token['access_token']), $ttl);
        }

        return $token['access_token'];
    }

    public static function tokenCacheKey(int $tenantId, array $account): string
    {
        return "tenant:{$tenantId}:fcm_access_token:".sha1(($account['client_email'] ?? '').'|'.($account['private_key_id'] ?? $account['private_key'] ?? ''));
    }

    /**
     * FCM data values must be strings: other values are sent as JSON (the app reads `link`
     * either way), nulls and keys FCM reserves are left out.
     *
     * @return array<string, string>
     */
    public static function dataPayload(?array $data): array
    {
        $payload = [];

        foreach ($data ?? [] as $key => $value) {
            $key = (string) $key;

            if ($value === null || in_array($key, self::RESERVED_DATA_KEYS, true) || str_starts_with($key, 'google') || str_starts_with($key, 'gcm')) {
                continue;
            }

            $payload[$key] = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $payload;
    }

    /**
     * @param  array<string, string>  $data
     */
    public static function message(string $token, string $title, string $body, array $data, ?string $analyticsLabel = null): array
    {
        $message = [
            'token' => $token,
            'notification' => ['title' => $title, 'body' => $body],
            'android' => ['priority' => 'high', 'notification' => ['sound' => 'default']],
            'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
        ];

        if ($data !== []) {
            $message['data'] = $data;
        }

        if ($analyticsLabel !== null) {
            $message['fcm_options'] = ['analytics_label' => $analyticsLabel];
        }

        return ['message' => $message];
    }

    /**
     * UNREGISTERED (the app was removed or the token expired), or INVALID_ARGUMENT about the
     * token itself. INVALID_ARGUMENT about anything else in the message keeps the device.
     */
    public static function isInvalidToken(Response $response): bool
    {
        $error = (array) $response->json('error', []);
        $details = collect(is_array($error['details'] ?? null) ? $error['details'] : []);
        $codes = $details->pluck('errorCode')->filter()->all();

        if (in_array('UNREGISTERED', $codes, true)) {
            return true;
        }

        if (! in_array('INVALID_ARGUMENT', $codes, true) && ($error['status'] ?? null) !== 'INVALID_ARGUMENT') {
            return false;
        }

        $fields = $details->flatMap(fn ($detail) => is_array($detail['fieldViolations'] ?? null) ? $detail['fieldViolations'] : [])->pluck('field')->all();

        return in_array('message.token', $fields, true)
            || str_contains(strtolower((string) ($error['message'] ?? '')), 'registration token');
    }

    private static function errorText(Response $response): string
    {
        $error = (array) $response->json('error', []);
        $code = collect(is_array($error['details'] ?? null) ? $error['details'] : [])->pluck('errorCode')->filter()->first()
            ?? $error['status'] ?? 'HTTP '.$response->status();
        $message = is_string($error['message'] ?? null) ? $error['message'] : null;

        return $message ? "{$code}: {$message}" : $code;
    }

    /**
     * @throws FirebaseException
     */
    private static function oauthRequest(RequestInterface $request): ResponseInterface
    {
        try {
            $response = Http::timeout(self::HTTP_TIMEOUT)->connectTimeout(self::CONNECT_TIMEOUT)
                ->withBody((string) $request->getBody(), $request->getHeaderLine('Content-Type'))
                ->send($request->getMethod(), (string) $request->getUri());
        } catch (ConnectionException $e) {
            throw new FirebaseException('Google could not be reached to sign in with the Firebase server key.', previous: $e);
        }

        if (! $response->successful()) {
            $reason = $response->json('error_description') ?? $response->json('error') ?? 'HTTP '.$response->status();

            throw new FirebaseException('Google refused the Firebase server key: '.(is_string($reason) ? $reason : 'HTTP '.$response->status()));
        }

        return $response->toPsrResponse();
    }
}
