<?php

namespace App\Filament\Schemas;

use App\Filament\Guides\Guide;
use App\Filament\Guides\GuideLink;
use App\Filament\Resources\TenantResource;
use App\Models\DeviceToken;
use App\Models\Tenant;
use App\Services\Push\Firebase\FirebaseException;
use App\Services\Push\Firebase\FirebaseFiles;
use App\Services\Push\Firebase\FirebaseMessaging;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Firebase on the Client form (card 3.20), staff only: the client's server key (service account)
 * and the Android and iOS app files, each saved right away by its own action, plus a test push.
 * The server key is never shown again (only its project and account) and none of it reaches a
 * client's browser; every action rejects anyone who isn't staff.
 */
class FirebaseSettings
{
    public static function make(): Section
    {
        return Section::make('Firebase')
            ->key('firebase')
            ->description('Push notifications go through the client\'s own Firebase project. Only YottoCode staff see this.')
            ->visible(fn (string $operation): bool => TenantResource::isStaff() && $operation === 'edit')
            ->schema([
                // Card 5.5: the steps the client follows to create the project and add us as Owner.
                GuideLink::inForm(Guide::Firebase, 'guide-firebase', label: 'Guide for the client'),
                // Card 10.3: the app files go into the app build.
                NewBuildNotice::make(fn (?Tenant $record): ?Tenant => $record, 'firebase-new-build-notice', staff: true),
                Text::make(fn (?Tenant $record): string => self::serverKeySummary($record)),
                Text::make(fn (?Tenant $record): string => self::androidSummary($record)),
                Text::make(fn (?Tenant $record): string => self::iosSummary($record)),
                Actions::make([
                    self::serverKeyAction(),
                    self::androidAction(),
                    self::iosAction(),
                    self::downloadAction(),
                    self::testPushAction(),
                ])->key('firebase-actions'),
            ])
            ->columnSpanFull();
    }

    public static function serverKeySummary(?Tenant $tenant): string
    {
        if (! $tenant?->hasFirebase()) {
            return 'Server key: none yet. Pushes to this client\'s app are refused until one is saved.';
        }

        $account = $tenant->firebase_service_account;

        return "Server key saved: project {$account['project_id']}, {$account['client_email']}.";
    }

    public static function androidSummary(?Tenant $tenant): string
    {
        if (blank($tenant?->firebase_android_config)) {
            return 'Android google-services.json: none yet.';
        }

        $config = FirebaseFiles::android($tenant->firebase_android_config);

        return "Android google-services.json saved: project {$config['project_id']}, ".implode(', ', $config['packages']).'.';
    }

    public static function iosSummary(?Tenant $tenant): string
    {
        if (blank($tenant?->firebase_ios_config)) {
            return 'iOS GoogleService-Info.plist: none yet.';
        }

        $config = FirebaseFiles::ios($tenant->firebase_ios_config);

        return "iOS GoogleService-Info.plist saved: project {$config['project_id']}, {$config['bundle_id']}.";
    }

    private static function serverKeyAction(): Action
    {
        return self::staffAction('firebaseServerKey')
            ->label(fn (Tenant $record): string => $record->hasFirebase() ? 'Replace server key' : 'Add server key')
            ->icon('heroicon-o-key')
            ->modalHeading('Firebase server key')
            ->modalDescription('The service account key from Firebase > Project settings > Service accounts > Generate new private key. It is stored encrypted and never shown again.')
            ->schema([
                Forms\Components\FileUpload::make('file')
                    ->label('Service account JSON file')
                    ->storeFiles(false)
                    ->maxSize(64),
                Forms\Components\Textarea::make('json')
                    ->label('Or paste its contents')
                    ->rows(6),
            ])
            ->action(function (Tenant $record, array $data, Action $action): void {
                $contents = self::upload($data['file'] ?? null) ?? (string) ($data['json'] ?? '');

                self::saveOrFail($action, function () use ($record, $contents): string {
                    $account = FirebaseFiles::serviceAccount($contents);

                    if (filled($record->firebase_android_config)) {
                        FirebaseFiles::assertSameProject($account['project_id'], FirebaseFiles::android($record->firebase_android_config)['project_id'], 'The saved google-services.json');
                    }

                    if (filled($record->firebase_ios_config)) {
                        FirebaseFiles::assertSameProject($account['project_id'], FirebaseFiles::ios($record->firebase_ios_config)['project_id'], 'The saved GoogleService-Info.plist');
                    }

                    $record->forceFill(['firebase_service_account' => $account])->save();

                    return 'Firebase server key saved';
                });
            });
    }

    private static function androidAction(): Action
    {
        return self::staffAction('firebaseAndroidConfig')
            ->label('Upload google-services.json')
            ->icon('heroicon-o-device-phone-mobile')
            ->modalHeading('Android google-services.json')
            ->schema([
                Forms\Components\FileUpload::make('file')
                    ->label('google-services.json')
                    ->storeFiles(false)
                    ->maxSize(64)
                    ->required(),
            ])
            ->action(function (Tenant $record, array $data, Action $action): void {
                $contents = (string) self::upload($data['file'] ?? null);

                self::saveOrFail($action, function () use ($record, $contents): string {
                    $config = FirebaseFiles::android($contents);
                    FirebaseFiles::assertSameProject($record->firebaseProjectId(), $config['project_id'], 'This google-services.json');
                    $record->forceFill(['firebase_android_config' => $contents])->save();

                    return 'Android google-services.json saved';
                });
            });
    }

    private static function iosAction(): Action
    {
        return self::staffAction('firebaseIosConfig')
            ->label('Upload GoogleService-Info.plist')
            ->icon('heroicon-o-device-phone-mobile')
            ->modalHeading('iOS GoogleService-Info.plist')
            ->schema([
                Forms\Components\FileUpload::make('file')
                    ->label('GoogleService-Info.plist')
                    ->storeFiles(false)
                    ->maxSize(64)
                    ->required(),
            ])
            ->action(function (Tenant $record, array $data, Action $action): void {
                $contents = (string) self::upload($data['file'] ?? null);

                self::saveOrFail($action, function () use ($record, $contents): string {
                    $config = FirebaseFiles::ios($contents);
                    FirebaseFiles::assertSameProject($record->firebaseProjectId(), $config['project_id'], 'This GoogleService-Info.plist');
                    $record->forceFill(['firebase_ios_config' => $contents])->save();

                    return 'iOS GoogleService-Info.plist saved';
                });
            });
    }

    /**
     * Both app files in one zip, for the client's app build (or `php artisan client:firebase-files`).
     */
    private static function downloadAction(): Action
    {
        return self::staffAction('firebaseDownloadAppFiles')
            ->label('Download app files')
            ->icon('heroicon-o-arrow-down-tray')
            ->action(function (Tenant $record): ?StreamedResponse {
                $files = FirebaseFiles::appFiles($record);

                if ($files === []) {
                    Notification::make()->danger()->title('No app files yet')->body('Upload google-services.json and GoogleService-Info.plist first.')->send();

                    return null;
                }

                $zip = self::zip($files);

                return response()->streamDownload(function () use ($zip): void {
                    echo $zip;
                }, self::zipName($record), ['Content-Type' => 'application/zip']);
            });
    }

    public static function zipName(Tenant $tenant): string
    {
        return (Str::slug($tenant->name) ?: 'client-'.$tenant->id).'-firebase-app-files.zip';
    }

    /**
     * @param  array<string, string>  $files  file name => contents
     */
    public static function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'firebase-zip-');

        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);

            foreach ($files as $name => $contents) {
                $zip->addFromString($name, $contents);
            }

            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private static function testPushAction(): Action
    {
        return self::staffAction('firebaseTestPush')
            ->label('Send test push')
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading('Send a test push')
            ->modalSubmitActionLabel('Send')
            ->schema([
                Forms\Components\Select::make('device_id')
                    ->label('Device')
                    ->options(fn (Tenant $record): array => self::deviceOptions($record))
                    ->required()
                    ->helperText('The client\'s 50 most recently active devices.'),
                Forms\Components\TextInput::make('title')
                    ->default('Test notification')
                    ->required()
                    ->maxLength(255),
                Forms\Components\Textarea::make('message')
                    ->default('This is a test push from YottoCode.')
                    ->required()
                    ->maxLength(500),
            ])
            ->action(function (Tenant $record, array $data): void {
                $device = DeviceToken::where('tenant_id', $record->id)->whereKey($data['device_id'] ?? null)->first();

                if (! $device) {
                    Notification::make()->danger()->title('Pick one of this client\'s devices')->send();

                    return;
                }

                try {
                    $result = app(FirebaseMessaging::class)->send($record, [$device->push_token], $data['title'], $data['message']);
                } catch (FirebaseException $e) {
                    Notification::make()->danger()->title('Test push not sent')->body($e->getMessage())->send();

                    return;
                }

                $result['sent'] > 0
                    ? Notification::make()->success()->title('Test push sent')->body('Firebase accepted the push for '.self::deviceLabel($device).'.')->send()
                    : Notification::make()->danger()->title('Test push failed')->body(($result['error'] ?? 'Unknown error').($result['removed'] !== [] ? '. The device is no longer registered and was removed.' : ''))->persistent()->send();
            });
    }

    /**
     * @return array<int, string>
     */
    public static function deviceOptions(Tenant $tenant): array
    {
        return DeviceToken::where('tenant_id', $tenant->id)
            ->latest('last_active_at')
            ->latest('id')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (DeviceToken $device): array => [$device->id => self::deviceLabel($device)])
            ->all();
    }

    private static function deviceLabel(DeviceToken $device): string
    {
        return implode(' · ', array_filter([
            $device->platform ? Str::ucfirst($device->platform) : 'Unknown platform',
            $device->app_version ? 'app '.$device->app_version : null,
            $device->customer_id ? 'signed in' : 'guest',
            $device->last_active_at ? 'active '.$device->last_active_at->diffForHumans() : null,
            '…'.Str::substr($device->push_token, -8),
        ]));
    }

    private static function staffAction(string $name): Action
    {
        return Action::make($name)
            ->visible(fn (): bool => TenantResource::isStaff())
            ->authorize(fn (): bool => TenantResource::isStaff());
    }

    /**
     * The upload's contents. Livewire's temporary copy is deleted right away (also when the file is
     * then refused), so no key or app file is left in livewire-tmp until its daily cleanup.
     */
    private static function upload(mixed $file): ?string
    {
        $file = Arr::first(Arr::wrap($file));

        if (! $file instanceof UploadedFile) {
            return null;
        }

        try {
            return (string) $file->get();
        } finally {
            $file instanceof TemporaryUploadedFile ? $file->delete() : @unlink($file->getRealPath());
        }
    }

    /**
     * Runs the save; a file that doesn't pass keeps the modal open with the reason.
     *
     * @param  \Closure(): string  $save  returns the success title
     */
    private static function saveOrFail(Action $action, \Closure $save): void
    {
        try {
            $title = $save();
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Not saved')->body($e->getMessage())->persistent()->send();

            $action->halt();
        }

        Notification::make()->success()->title($title)->send();
    }
}
