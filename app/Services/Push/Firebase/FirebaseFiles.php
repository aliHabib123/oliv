<?php

namespace App\Services\Push\Firebase;

use App\Models\Tenant;
use InvalidArgumentException;

/**
 * Reads and checks the three Firebase files staff enter for a client (card 3.20): the service
 * account (server key), Android google-services.json and iOS GoogleService-Info.plist.
 * Every method throws InvalidArgumentException with a message staff can act on.
 */
class FirebaseFiles
{
    public const MAX_BYTES = 64 * 1024;

    public const ANDROID_FILE = 'google-services.json';

    public const IOS_FILE = 'GoogleService-Info.plist';

    /**
     * The client's saved app files for its app build, decrypted, by file name; a platform
     * without a saved file is left out.
     *
     * @return array<string, string>
     */
    public static function appFiles(Tenant $tenant): array
    {
        return array_filter([
            self::ANDROID_FILE => $tenant->firebase_android_config,
            self::IOS_FILE => $tenant->firebase_ios_config,
        ], fn (?string $contents): bool => filled($contents));
    }

    /**
     * @return array<string, mixed> the service account as Google issued it
     */
    public static function serviceAccount(string $contents): array
    {
        $account = self::json($contents, 'The service account');

        if (($account['type'] ?? null) !== 'service_account') {
            throw new InvalidArgumentException('This isn\'t a service account key: its "type" must be "service_account". In Firebase, open Project settings > Service accounts and click "Generate new private key".');
        }

        foreach (['project_id', 'client_email', 'private_key'] as $field) {
            if (! is_string($account[$field] ?? null) || trim($account[$field]) === '') {
                throw new InvalidArgumentException("The service account has no \"{$field}\".");
            }
        }

        if (! filter_var($account['client_email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('The service account\'s "client_email" isn\'t an email address.');
        }

        if (openssl_pkey_get_private($account['private_key']) === false) {
            throw new InvalidArgumentException('The service account\'s "private_key" isn\'t a valid private key.');
        }

        return $account;
    }

    /**
     * @return array{project_id: string, packages: list<string>}
     */
    public static function android(string $contents): array
    {
        $config = self::json($contents, 'google-services.json');
        $projectId = $config['project_info']['project_id'] ?? null;

        $packages = collect(is_array($config['client'] ?? null) ? $config['client'] : [])
            ->map(fn ($client) => is_array($client) ? ($client['client_info']['android_client_info']['package_name'] ?? null) : null)
            ->filter(fn ($package) => is_string($package) && $package !== '')
            ->values()
            ->all();

        if (! is_string($projectId) || $projectId === '' || $packages === []) {
            throw new InvalidArgumentException('This isn\'t an Android google-services.json: it needs project_info.project_id and an Android app (package_name). Download it from Firebase > Project settings > Your apps > Android.');
        }

        return ['project_id' => $projectId, 'packages' => $packages];
    }

    /**
     * @return array{project_id: string, bundle_id: string}
     */
    public static function ios(string $contents): array
    {
        self::checkSize($contents, 'GoogleService-Info.plist');

        if (str_starts_with($contents, 'bplist')) {
            throw new InvalidArgumentException('This GoogleService-Info.plist is in binary form. Upload the file as downloaded from Firebase (XML).');
        }

        $values = self::plistValues($contents);

        foreach (['PROJECT_ID', 'BUNDLE_ID', 'GOOGLE_APP_ID'] as $key) {
            if (! is_string($values[$key] ?? null) || $values[$key] === '') {
                throw new InvalidArgumentException("This isn't an iOS GoogleService-Info.plist: it has no {$key}. Download it from Firebase > Project settings > Your apps > iOS.");
            }
        }

        return ['project_id' => $values['PROJECT_ID'], 'bundle_id' => $values['BUNDLE_ID']];
    }

    /**
     * Each app file must belong to the service account's Firebase project.
     */
    public static function assertSameProject(?string $serviceAccountProject, ?string $fileProject, string $file): void
    {
        if ($serviceAccountProject !== null && $fileProject !== null && $serviceAccountProject !== $fileProject) {
            throw new InvalidArgumentException("{$file} is for the Firebase project \"{$fileProject}\", but the server key is for \"{$serviceAccountProject}\". Use files from the same project.");
        }
    }

    private static function json(string $contents, string $what): array
    {
        self::checkSize($contents, $what);

        $decoded = json_decode(trim($contents), true);

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException("{$what} isn't valid JSON.");
        }

        return $decoded;
    }

    private static function checkSize(string $contents, string $what): void
    {
        if (trim($contents) === '') {
            throw new InvalidArgumentException("{$what} is empty.");
        }

        if (strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException("{$what} is too large to be a Firebase file.");
        }
    }

    /**
     * The top-level string values of an XML plist dict.
     *
     * @return array<string, string>
     */
    private static function plistValues(string $contents): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, options: LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false || $xml->getName() !== 'plist' || ! isset($xml->dict)) {
            throw new InvalidArgumentException('This isn\'t an iOS GoogleService-Info.plist (not a plist file).');
        }

        $values = [];
        $key = null;

        foreach ($xml->dict->children() as $node) {
            if ($node->getName() === 'key') {
                $key = (string) $node;
            } elseif ($key !== null) {
                $values[$key] = $node->getName() === 'string' ? (string) $node : null;
                $key = null;
            }
        }

        return array_filter($values, fn ($value) => $value !== null);
    }
}
