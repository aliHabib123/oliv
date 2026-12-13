<?php

namespace Tests\Feature\Push;

use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Schemas\FirebaseSettings;
use App\Models\DeviceToken;
use App\Models\Tenant;
use App\Services\Push\Firebase\FirebaseFiles;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\FakesFirebase;
use Tests\TestCase;

/**
 * Card 3.20: staff enter a client's Firebase server key and app files on the Client form and
 * send a test push; clients never see or set any of it.
 */
class FirebaseSettingsTest extends TestCase
{
    use FakesFirebase;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        // Before setUpPortal(), whose catch-all fake would answer Google's calls.
        $this->fakeFirebase();
        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    private function action(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('firebase.firebase-actions', 'form');
    }

    private function asStaff(): Testable
    {
        $this->actingAs($this->makeStaff());

        return Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()]);
    }

    private function upload(string $name, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    public function test_staff_paste_the_service_account_and_it_is_stored_encrypted(): void
    {
        $this->asStaff()
            ->callAction($this->action('firebaseServerKey'), data: ['json' => self::serviceAccountJson()])
            ->assertNotified('Firebase server key saved');

        $this->tenant->refresh();
        $this->assertTrue($this->tenant->hasFirebase());
        $this->assertSame(self::serviceAccount(), $this->tenant->firebase_service_account);

        $raw = DB::table('tenants')->where('id', $this->tenant->id)->value('firebase_service_account');
        $this->assertStringNotContainsString('PRIVATE KEY', $raw);
        $this->assertStringNotContainsString('acme-app', $raw);
        $this->assertArrayNotHasKey('firebase_service_account', $this->tenant->toArray());
    }

    public function test_staff_upload_the_service_account_file(): void
    {
        $this->asStaff()
            ->callAction($this->action('firebaseServerKey'), data: ['file' => $this->upload('acme-firebase-adminsdk.json', self::serviceAccountJson())])
            ->assertNotified('Firebase server key saved');

        $this->assertSame('acme-app', $this->tenant->refresh()->firebaseProjectId());
    }

    public function test_uploaded_files_are_not_left_in_livewire_temporary_storage(): void
    {
        Storage::fake(FileUploadConfiguration::disk());
        $temporary = fn (): array => FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::directory());

        $page = $this->asStaff()
            ->callAction($this->action('firebaseServerKey'), data: ['file' => $this->upload('key.json', self::serviceAccountJson())])
            ->assertNotified('Firebase server key saved');
        $this->assertSame([], $temporary(), 'Deleted after a save.');

        $this->asStaff()->callAction($this->action('firebaseServerKey'), data: ['file' => $this->upload('key.json', self::serviceAccountJson(overrides: ['type' => 'user']))])
            ->assertNotified('Not saved');
        $this->assertSame([], $temporary(), 'Deleted after a refused key.');
        $this->asStaff()->callAction($this->action('firebaseAndroidConfig'), data: ['file' => $this->upload('google-services.json', self::googleServicesJson('someone-else'))])
            ->assertNotified('Not saved');
        $this->assertSame([], $temporary(), 'Deleted after a refused app file.');
        $page->callAction($this->action('firebaseIosConfig'), data: ['file' => $this->upload('GoogleService-Info.plist', self::googleServiceInfoPlist())])
            ->assertNotified('iOS GoogleService-Info.plist saved');
        $this->assertSame([], $temporary(), 'Deleted after a refused upload too.');
    }

    public function test_the_key_is_never_shown_back_only_its_project_and_account(): void
    {
        $this->withFirebase($this->tenant);

        $page = $this->asStaff()
            ->assertSee('Server key saved: project acme-app, firebase-adminsdk@acme-app.iam.gserviceaccount.com.')
            ->assertSee('Replace server key')
            ->assertDontSee('PRIVATE KEY');

        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($page->get('data')));
        $this->assertArrayNotHasKey('firebase_service_account', $page->get('data'));
    }

    public function test_a_file_that_is_not_a_service_account_is_refused(): void
    {
        $cases = [
            'not json' => 'not json',
            'google-services.json' => self::googleServicesJson(),
            'wrong type' => self::serviceAccountJson(overrides: ['type' => 'authorized_user']),
            'no project' => self::serviceAccountJson(overrides: ['project_id' => '']),
            'no email' => self::serviceAccountJson(overrides: ['client_email' => null]),
            'bad key' => self::serviceAccountJson(overrides: ['private_key' => "-----BEGIN PRIVATE KEY-----\nnope\n-----END PRIVATE KEY-----\n"]),
        ];

        foreach ($cases as $case => $contents) {
            $this->asStaff()
                ->callAction($this->action('firebaseServerKey'), data: ['json' => $contents])
                ->assertNotified('Not saved');

            $this->assertFalse($this->tenant->refresh()->hasFirebase(), $case);
        }
    }

    public function test_staff_upload_the_app_files_of_the_same_project(): void
    {
        $this->withFirebase($this->tenant);

        $this->asStaff()
            ->callAction($this->action('firebaseAndroidConfig'), data: ['file' => $this->upload('google-services.json', self::googleServicesJson())])
            ->assertNotified('Android google-services.json saved')
            ->callAction($this->action('firebaseIosConfig'), data: ['file' => $this->upload('GoogleService-Info.plist', self::googleServiceInfoPlist())])
            ->assertNotified('iOS GoogleService-Info.plist saved')
            ->assertSee('Android google-services.json saved: project acme-app, com.acme.app.')
            ->assertSee('iOS GoogleService-Info.plist saved: project acme-app, com.acme.app.');

        $this->tenant->refresh();
        $this->assertSame(self::googleServicesJson(), $this->tenant->firebase_android_config);
        $this->assertSame(self::googleServiceInfoPlist(), $this->tenant->firebase_ios_config);

        $raw = (array) DB::table('tenants')->where('id', $this->tenant->id)->first(['firebase_android_config', 'firebase_ios_config']);
        $this->assertStringNotContainsString('acme-app', implode('', $raw), 'Stored encrypted, in the database, not on a disk.');
        $this->assertArrayNotHasKey('firebase_android_config', $this->tenant->toArray());
    }

    public function test_app_files_must_be_the_right_file_of_the_right_project(): void
    {
        $this->withFirebase($this->tenant);
        $page = $this->asStaff();

        foreach ([
            ['firebaseAndroidConfig', 'google-services.json', self::googleServiceInfoPlist()],
            ['firebaseAndroidConfig', 'google-services.json', self::googleServicesJson('someone-else')],
            ['firebaseIosConfig', 'GoogleService-Info.plist', self::googleServicesJson()],
            ['firebaseIosConfig', 'GoogleService-Info.plist', "bplist00\x00\x01binary"],
            ['firebaseIosConfig', 'GoogleService-Info.plist', self::googleServiceInfoPlist('someone-else')],
        ] as [$action, $name, $contents]) {
            $page->callAction($this->action($action), data: ['file' => $this->upload($name, $contents)])->assertNotified('Not saved');
        }

        $this->tenant->refresh();
        $this->assertNull($this->tenant->firebase_android_config);
        $this->assertNull($this->tenant->firebase_ios_config);
    }

    public function test_a_server_key_of_another_project_than_the_saved_app_files_is_refused(): void
    {
        $this->tenant->forceFill(['firebase_android_config' => self::googleServicesJson('acme-app')])->save();

        $this->asStaff()
            ->callAction($this->action('firebaseServerKey'), data: ['json' => self::serviceAccountJson('someone-else')])
            ->assertNotified('Not saved');

        $this->assertFalse($this->tenant->refresh()->hasFirebase());
    }

    public function test_the_file_checks_explain_what_is_wrong(): void
    {
        $this->assertSame(['project_id' => 'acme-app', 'packages' => ['com.acme.app']], FirebaseFiles::android(self::googleServicesJson()));
        $this->assertSame(['project_id' => 'acme-app', 'bundle_id' => 'com.acme.app'], FirebaseFiles::ios(self::googleServiceInfoPlist()));

        try {
            FirebaseFiles::assertSameProject('acme-app', 'other-app', 'This google-services.json');
            $this->fail('Different projects pass.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('This google-services.json is for the Firebase project "other-app", but the server key is for "acme-app". Use files from the same project.', $e->getMessage());
        }

        $this->expectExceptionMessage('This isn\'t a service account key');
        FirebaseFiles::serviceAccount(self::googleServicesJson());
    }

    public function test_clients_never_see_or_set_firebase(): void
    {
        $this->withFirebase($this->tenant);
        $this->actingAs($this->makeClient($this->tenant));

        $page = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertDontSee('Firebase')
            ->assertDontSee('acme-app');

        foreach (['firebaseServerKey', 'firebaseAndroidConfig', 'firebaseIosConfig', 'firebaseTestPush'] as $name) {
            $page->assertActionDoesNotExist($this->action($name));

            try {
                $page->callAction($this->action($name), data: ['json' => self::serviceAccountJson('client-app')]);
                $this->fail("{$name} could be called by a client.");
            } catch (ActionNotResolvableException) {
            }
        }

        $page->set('data.firebase_service_account', self::serviceAccount('client-app'))
            ->set('data.firebase_android_config', 'tampered')
            ->call('save');

        $this->tenant->refresh();
        $this->assertSame('acme-app', $this->tenant->firebaseProjectId());
        $this->assertNull($this->tenant->firebase_android_config);
        $this->assertSame([], $this->fcmSent);
        $this->assertContains('firebase_service_account', EditTenant::STAFF_ONLY_FIELDS);
        $this->assertNotContains('firebase_service_account', $this->tenant->getFillable());
    }

    public function test_staff_send_a_test_push_to_one_of_the_clients_devices(): void
    {
        $this->withFirebase($this->tenant);
        $device = DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'fcm-token-1', platform: 'ios', appVersion: '1.2.0');
        $other = DeviceToken::registerToken(tenantId: Tenant::create(['name' => 'Other', 'status' => 'active'])->id, pushToken: 'foreign-token');

        $this->assertSame([$device->id], array_keys(FirebaseSettings::deviceOptions($this->tenant)));

        $page = $this->asStaff()
            ->callAction($this->action('firebaseTestPush'), data: ['device_id' => $device->id, 'title' => 'Hi', 'message' => 'Test'])
            ->assertHasNoFormErrors()
            ->assertNotified('Test push sent');

        $this->assertSame(['fcm-token-1'], $this->fcmTokens());
        $this->assertSame('acme-app', $this->fcmSent[0]['project']);
        $this->assertSame(['title' => 'Hi', 'body' => 'Test'], $this->fcmSent[0]['message']['notification']);

        $page->callAction($this->action('firebaseTestPush'), data: ['device_id' => $other->id, 'title' => 'Hi', 'message' => 'Test']);
        $this->assertSame(['fcm-token-1'], $this->fcmTokens(), 'Another client\'s device is never sent to.');
    }

    public function test_a_test_push_to_an_unregistered_device_reports_it_and_removes_it(): void
    {
        $this->withFirebase($this->tenant);
        $device = DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'stale-token');
        $this->fcmRespond = fn () => self::unregistered();

        $this->asStaff()
            ->callAction($this->action('firebaseTestPush'), data: ['device_id' => $device->id, 'title' => 'Hi', 'message' => 'Test'])
            ->assertNotified('Test push failed');

        $this->assertModelMissing($device);
    }

    public function test_a_test_push_without_a_server_key_is_refused_clearly(): void
    {
        $device = DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'fcm-token-1');

        $this->asStaff()
            ->assertSee('Server key: none yet.')
            ->callAction($this->action('firebaseTestPush'), data: ['device_id' => $device->id, 'title' => 'Hi', 'message' => 'Test'])
            ->assertNotified('Test push not sent');

        $this->assertSame([], $this->fcmSent);
        $this->assertSame(0, $this->oauthCalls);
    }

    public function test_the_section_is_on_the_edit_form_only(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(TenantResource::getUrl('create'))->assertOk()->assertDontSee('Add server key');
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()->assertSee('Add server key');
    }
}
