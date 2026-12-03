<?php

namespace Tests\Feature\Push;

use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Models\Tenant;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\FakesFirebase;
use Tests\TestCase;
use ZipArchive;

/**
 * Card 3.20 item 3: a client's Firebase app files leave the portal only for its app build, through
 * `client:firebase-files` (owner-only files outside any git repository) or a staff download.
 */
class FirebaseAppFilesExportTest extends TestCase
{
    use FakesFirebase;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme Store', 'status' => 'active']);
        $this->out = sys_get_temp_dir().'/yc-firebase-test-'.Str::random(8).'/acme';
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->out));

        parent::tearDown();
    }

    private function withAppFiles(bool $android = true, bool $ios = true): void
    {
        $this->tenant->forceFill([
            'firebase_android_config' => $android ? self::googleServicesJson() : null,
            'firebase_ios_config' => $ios ? self::googleServiceInfoPlist() : null,
        ])->save();
    }

    private function export(string $client, ?string $out = null): array
    {
        $code = Artisan::call('client:firebase-files', ['client' => $client, '--out' => $out ?? $this->out]);

        return [$code, Artisan::output()];
    }

    public function test_the_command_writes_both_files_owner_only_and_prints_the_config_snippet(): void
    {
        $this->withAppFiles();

        [$code, $output] = $this->export((string) $this->tenant->id);

        $this->assertSame(0, $code, $output);
        $android = realpath($this->out.'/google-services.json');
        $ios = realpath($this->out.'/GoogleService-Info.plist');
        $this->assertSame(self::googleServicesJson(), file_get_contents($android));
        $this->assertSame(self::googleServiceInfoPlist(), file_get_contents($ios));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($android)), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($ios)), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->out)), -4));

        $snippet = json_encode(['firebase' => ['android' => $android, 'ios' => $ios]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString($snippet, $output);
        $this->assertSame([], glob($this->out.'/.firebase-*'), 'No temporary files left.');
    }

    public function test_the_client_can_be_given_by_app_key_and_existing_files_are_replaced(): void
    {
        $this->withAppFiles();
        File::makeDirectory($this->out, 0755, true);
        file_put_contents($this->out.'/google-services.json', 'old');

        [$code] = $this->export($this->tenant->app_key);

        $this->assertSame(0, $code);
        $this->assertSame(self::googleServicesJson(), file_get_contents($this->out.'/google-services.json'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->out.'/google-services.json')), -4));
    }

    public function test_the_command_refuses_a_folder_inside_a_git_repository(): void
    {
        $this->withAppFiles();
        $inside = base_path('storage/framework/testing/firebase-'.Str::random(6));

        [$code, $output] = $this->export((string) $this->tenant->id, $inside);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('is inside the git repository '.realpath(base_path()), $output);
        $this->assertDirectoryDoesNotExist($inside);
    }

    public function test_missing_files_are_reported(): void
    {
        [$code, $output] = $this->export((string) $this->tenant->id);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Acme Store has no Firebase app files yet', $output);
        $this->assertDirectoryDoesNotExist($this->out);

        $this->withAppFiles(ios: false);
        [$code, $output] = $this->export((string) $this->tenant->id);

        $this->assertSame(0, $code);
        $this->assertFileExists($this->out.'/google-services.json');
        $this->assertFileDoesNotExist($this->out.'/GoogleService-Info.plist');
        $this->assertStringContainsString('Acme Store has no GoogleService-Info.plist yet', $output);
        $this->assertStringNotContainsString('"ios"', $output);
    }

    public function test_an_unknown_client_or_no_folder_is_an_error(): void
    {
        $this->assertSame(1, $this->export('999')[0]);
        $this->assertSame(1, $this->export('not-an-app-key')[0]);
        $this->withAppFiles();
        $this->assertSame(1, Artisan::call('client:firebase-files', ['client' => (string) $this->tenant->id]));
        $this->assertStringContainsString('Pass --out=', Artisan::output());
    }

    private function downloadAction(): TestAction
    {
        return TestAction::make('firebaseDownloadAppFiles')->schemaComponent('firebase.firebase-actions', 'form');
    }

    public function test_staff_download_both_files_as_a_zip(): void
    {
        $this->withAppFiles();
        $this->actingAs($this->makeStaff());

        $page = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction($this->downloadAction())
            ->assertFileDownloaded('acme-store-firebase-app-files.zip', contentType: 'application/zip');

        $path = tempnam(sys_get_temp_dir(), 'zip-test-');
        file_put_contents($path, base64_decode(data_get($page->effects, 'download.content')));
        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertSame(2, $zip->numFiles);
        $this->assertSame(self::googleServicesJson(), $zip->getFromName('google-services.json'));
        $this->assertSame(self::googleServiceInfoPlist(), $zip->getFromName('GoogleService-Info.plist'));
        $zip->close();
        unlink($path);
    }

    public function test_the_download_without_files_says_so(): void
    {
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction($this->downloadAction())
            ->assertNotified('No app files yet')
            ->assertNoFileDownloaded();
    }

    public function test_clients_cannot_download_the_files(): void
    {
        $this->withAppFiles();
        $this->actingAs($this->makeClient($this->tenant));
        $page = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertActionDoesNotExist($this->downloadAction());

        $this->expectException(ActionNotResolvableException::class);
        $page->callAction($this->downloadAction());
    }
}
