<?php

namespace Tests\Support;

use App\Models\Tenant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Firebase files for tests and a fake of Google's OAuth token endpoint and FCM HTTP v1 (card 3.20).
 * $fcmSent lists every FCM request as {project, token, message}; $fcmRespond, when set, answers
 * one (null means accepted).
 */
trait FakesFirebase
{
    /** @var list<array{project: string, token: string, message: array, authorization: string}> */
    protected array $fcmSent = [];

    protected int $oauthCalls = 0;

    /** @var null|\Closure(): mixed answers Google's token endpoint instead of a valid token */
    protected ?\Closure $oauthRespond = null;

    /** @var null|\Closure(string, int): mixed */
    protected ?\Closure $fcmRespond = null;

    private static ?string $firebaseTestKey = null;

    protected static function privateKey(): string
    {
        if (self::$firebaseTestKey === null) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
            self::$firebaseTestKey = $pem;
        }

        return self::$firebaseTestKey;
    }

    protected static function serviceAccount(string $projectId = 'acme-app', array $overrides = []): array
    {
        return array_merge([
            'type' => 'service_account',
            'project_id' => $projectId,
            'private_key_id' => 'key-'.$projectId,
            'private_key' => self::privateKey(),
            'client_email' => "firebase-adminsdk@{$projectId}.iam.gserviceaccount.com",
            'client_id' => '1234567890',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], $overrides);
    }

    protected static function serviceAccountJson(string $projectId = 'acme-app', array $overrides = []): string
    {
        return json_encode(self::serviceAccount($projectId, $overrides), JSON_PRETTY_PRINT);
    }

    protected static function googleServicesJson(string $projectId = 'acme-app', string $package = 'com.acme.app'): string
    {
        return json_encode([
            'project_info' => ['project_number' => '1234567890', 'project_id' => $projectId, 'storage_bucket' => "{$projectId}.appspot.com"],
            'client' => [[
                'client_info' => ['mobilesdk_app_id' => '1:1234567890:android:abc', 'android_client_info' => ['package_name' => $package]],
                'api_key' => [['current_key' => 'AIzaSyTest']],
            ]],
            'configuration_version' => '1',
        ], JSON_PRETTY_PRINT);
    }

    protected static function googleServiceInfoPlist(string $projectId = 'acme-app', string $bundleId = 'com.acme.app'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>API_KEY</key>
	<string>AIzaSyTest</string>
	<key>GCM_SENDER_ID</key>
	<string>1234567890</string>
	<key>PLIST_VERSION</key>
	<string>1</string>
	<key>BUNDLE_ID</key>
	<string>{$bundleId}</string>
	<key>PROJECT_ID</key>
	<string>{$projectId}</string>
	<key>IS_GCM_ENABLED</key>
	<true></true>
	<key>GOOGLE_APP_ID</key>
	<string>1:1234567890:ios:abc</string>
</dict>
</plist>
XML;
    }

    protected function withFirebase(Tenant $tenant, string $projectId = 'acme-app'): Tenant
    {
        $tenant->forceFill(['firebase_service_account' => self::serviceAccount($projectId)])->save();

        return $tenant;
    }

    protected function fakeFirebase(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => function (Request $request) {
                $this->oauthCalls++;

                return ($this->oauthRespond ? ($this->oauthRespond)() : null) ?? Http::response(['access_token' => 'ya29.test-'.$this->oauthCalls, 'expires_in' => 3599, 'token_type' => 'Bearer']);
            },
            'fcm.googleapis.com/*' => function (Request $request) {
                preg_match('#/v1/projects/([^/]+)/messages:send#', $request->url(), $match);
                $this->fcmSent[] = [
                    'project' => $match[1] ?? '',
                    'token' => $request['message']['token'],
                    'message' => $request['message'],
                    'authorization' => $request->header('Authorization')[0] ?? '',
                ];

                return ($this->fcmRespond ? ($this->fcmRespond)($request['message']['token'], count($this->fcmSent)) : null)
                    ?? Http::response(['name' => "projects/{$match[1]}/messages/".count($this->fcmSent)]);
            },
        ]);
    }

    /** @return list<string> */
    protected function fcmTokens(): array
    {
        $tokens = array_column($this->fcmSent, 'token');
        sort($tokens);

        return $tokens;
    }

    protected static function fcmError(int $status, string $code, string $message, array $details = []): PromiseInterface
    {
        return Http::response(['error' => [
            'code' => $status,
            'message' => $message,
            'status' => match ($status) {
                400 => 'INVALID_ARGUMENT',
                401 => 'UNAUTHENTICATED',
                403 => 'PERMISSION_DENIED',
                404 => 'NOT_FOUND',
                429 => 'RESOURCE_EXHAUSTED',
                default => 'INTERNAL',
            },
            'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $code], ...$details],
        ]], $status);
    }

    protected static function unregistered(): PromiseInterface
    {
        return self::fcmError(404, 'UNREGISTERED', 'Requested entity was not found.');
    }

    protected static function invalidToken(): PromiseInterface
    {
        return self::fcmError(400, 'INVALID_ARGUMENT', 'The registration token is not a valid FCM registration token', [
            ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'message.token', 'description' => 'Invalid registration token']]],
        ]);
    }
}
