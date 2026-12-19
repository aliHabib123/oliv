<?php

namespace Tests\Feature\Filament;

use App\Enums\StoreAssetKind;
use App\Filament\Pages\Setup;
use App\Filament\Pages\StoreListing as StoreListingPage;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\ClientStoreListing;
use App\Models\AppSubmission;
use App\Models\StoreListing;
use App\Models\StoreListingAsset;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Apps\SetupProgress;
use App\Services\AppSubmitter;
use App\Services\ClientStoreReset;
use App\Services\EditingLanguage;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupLock;
use App\Services\StoreListing\StoreListingAssets;
use App\Services\StoreListing\StoreListings;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;
use ZipArchive;

/**
 * Card 10.9: the optional store listing. Never a Setup step (not counted, never blocks "Submit my
 * app"); owner and admins edit it, staff read it on the client; texts per language with the stores'
 * limits; pictures checked from their bytes, stored privately and served only to the people allowed;
 * staff export per store; a staff bell when it changes after the app is submitted (once an hour).
 */
class StoreListingTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        $this->setUpPortal();
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']],
            'default_language' => 'en',
        ]);
        $this->owner = $this->makeClient($this->tenant);
    }

    private function member(string $role, ?Tenant $tenant = null): User
    {
        $user = $this->makeClient($tenant ?? $this->tenant);
        $user->syncRoles([$role]);

        return $user;
    }

    private static function png(int $width, int $height, string $kind = 'opaque', string $name = 'shot.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, AppAssetsSettingsTest::png($width, $height, $kind));
    }

    private static function jpeg(int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);

        return UploadedFile::fake()->createWithContent('shot.jpg', (string) ob_get_clean());
    }

    private function submitted(): void
    {
        AppSubmission::create([
            'tenant_id' => $this->tenant->id,
            'submitted_by' => $this->owner->id,
            'submitted_at' => now(),
            'platforms' => ['ios', 'android'],
            'status' => AppSubmission::STATUS_OPEN,
        ]);
    }

    private function asset(StoreAssetKind $kind = StoreAssetKind::Iphone69, ?Tenant $tenant = null): StoreListingAsset
    {
        return StoreListingAssets::add($tenant ?? $this->tenant, $kind, [self::png(1320, 2868)])[0];
    }

    // ---- Optional: never a step, never in the way ----

    public function test_the_store_listing_is_optional_on_setup_and_never_counts(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $checklist = app(SetupChecklist::class);
        $before = [$checklist->progress($this->tenant), count($checklist->steps($this->tenant)), $checklist->readyToPublish($this->tenant)];

        $this->actingAs($this->owner)->get(Setup::getUrl())->assertOk()
            ->assertSeeInOrder(['Before we publish', 'Optional', 'Store listing'])
            ->assertSee('data-step="store_listing" data-state="optional"', false)
            ->assertSee(e(StoreListingPage::OPTIONAL_NOTE), false)
            ->assertSee('Open store listing')
            ->assertSee(e(StoreListingPage::getUrl()), false);

        // Filled in or not, nothing about Setup changes.
        app(StoreListings::class)->save($this->tenant, $this->owner, ['name' => ['en' => 'Acme Store'], 'collects_personal_data' => true]);
        $this->asset();
        SetupChecklist::forget($this->tenant->id);

        $this->assertSame($before, [$checklist->progress($this->tenant), count($checklist->steps($this->tenant)), $checklist->readyToPublish($this->tenant)]);
        $this->assertNotContains('store_listing', SetupChecklist::STEPS);
        $this->assertNotContains('Store listing', app(AppSubmitter::class)->stepsLeft($this->tenant));
        $this->assertNotContains('Store listing', app(SetupProgress::class)->forTenants([$this->tenant])[$this->tenant->id]['missing']);
    }

    public function test_an_empty_store_listing_never_blocks_submit(): void
    {
        $this->completeSetup($this->tenant);
        $this->assertSame(0, StoreListing::count());

        $submission = app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);

        $this->assertSame($this->tenant->id, $submission->tenant_id);
        $this->assertSame(0, StoreListing::count());
    }

    public function test_a_half_filled_store_listing_never_blocks_submit_or_locks_the_portal(): void
    {
        $this->completeSetup($this->tenant);
        app(StoreListings::class)->save($this->tenant, $this->owner, ['subtitle' => ['ar' => 'نص']]);
        $this->actingAs($this->owner);

        $this->assertFalse(SetupLock::isLocked());
        Livewire::test(Setup::class)->assertActionEnabled('submitApp');
        $this->assertNotNull(app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner));
    }

    public function test_while_the_first_steps_are_open_the_store_listing_waits_like_the_before_publish_steps(): void
    {
        $this->actingAs($this->owner)->get(Setup::getUrl())->assertOk()
            ->assertSee('data-step="store_listing" data-state="locked"', false)
            ->assertSee('Opens when the first 5 steps are done.')
            ->assertDontSee('Open store listing');
    }

    // ---- Access ----

    public function test_owner_and_admin_open_it_editors_do_not_and_staff_go_to_clients(): void
    {
        $this->actingAs($this->owner)->get(StoreListingPage::getUrl())->assertOk()->assertSee('Store listing')->assertSee(e(StoreListingPage::OPTIONAL_NOTE), false);
    }

    public function test_an_admin_opens_it(): void
    {
        $this->actingAs($this->member('admin'))->get(StoreListingPage::getUrl())->assertOk();
    }

    public function test_an_editor_cannot_open_it_and_setup_says_who_fills_it_in(): void
    {
        $editor = $this->member('editor');
        $this->completeCriticalSetup($this->tenant);

        $this->actingAs($editor)->get(StoreListingPage::getUrl())->assertForbidden();
        $this->get(Setup::getUrl())->assertOk()->assertSee('Your account owner or an admin can fill this in.')->assertDontSee('Open store listing');
    }

    public function test_staff_are_sent_to_the_clients_list_and_read_it_on_the_client(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(StoreListingPage::getUrl())->assertRedirect(TenantResource::getUrl());
        $this->get(TenantResource::getUrl('store-listing', ['record' => $this->tenant]))->assertOk()
            ->assertSee('Store listing: Acme')
            ->assertSee("The client hasn't filled it in", false);
    }

    public function test_clients_cannot_open_the_staff_tab_or_exports(): void
    {
        $this->actingAs($this->owner);

        $this->get(TenantResource::getUrl('store-listing', ['record' => $this->tenant]))->assertForbidden();
        $this->get(route('store-listing.export', ['tenant' => $this->tenant->id, 'store' => 'app-store', 'format' => 'txt']))->assertNotFound();
        $this->get(route('store-listing.zip', ['tenant' => $this->tenant->id]))->assertNotFound();
    }

    // ---- Prefill and saving ----

    public function test_a_new_listing_starts_from_what_we_know(): void
    {
        $this->settings($this->tenant, [
            'basic' => ['app_name' => 'Acme Flowers and Gifts Delivered Fast'],
            'contact' => ['email' => 'hello@acme.test'],
            'static_pages' => ['privacy_policy' => 'https://acme.test/privacy'],
        ]);
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->assertSet('data.name.en', 'Acme Flowers and Gifts Deliver')
            ->assertSet('data.support_email', 'hello@acme.test')
            ->assertSet('data.privacy_url', 'https://acme.test/privacy')
            ->assertSee('Not filled in yet.');
    }

    public function test_the_owner_saves_texts_per_language_and_answers(): void
    {
        $this->actingAs($this->owner);
        session([EditingLanguage::SESSION_KEY => 'ar']);

        Livewire::test(StoreListingPage::class)
            ->fillForm([
                'name' => ['en' => 'Acme', 'ar' => 'أكمي'],
                'subtitle' => ['en' => 'Flowers, same day'],
                'short_description' => ['en' => 'Order flowers in seconds.'],
                'description' => ['en' => "Fresh flowers.\nDelivered today.", 'ar' => 'زهور طازجة'],
                'keywords' => ['en' => 'flowers,gifts,roses'],
                'apple_category' => 'SHOPPING',
                'google_category' => 'SHOPPING',
                'support_email' => 'help@acme.test',
                'support_url' => 'https://acme.test/contact',
                'privacy_url' => 'https://acme.test/privacy',
                'marketing_url' => 'https://acme.test',
                // As the browser sends the Yes / No radios.
                'collects_personal_data' => '1',
                'personal_data_details' => 'Birthday for a gift',
                'has_ads' => '0',
                'age_restricted' => '0',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Store listing saved')
            // The saved answers come back as the form shows them, and save again as they are.
            ->assertSet('data.has_ads', 0)
            ->call('save')
            ->assertHasNoFormErrors();

        $listing = StoreListing::sole();
        $this->assertSame(['en' => 'Acme', 'ar' => 'أكمي'], $listing->name);
        $this->assertSame(['en' => "Fresh flowers.\nDelivered today.", 'ar' => 'زهور طازجة'], $listing->description);
        $this->assertSame('SHOPPING', $listing->apple_category);
        $this->assertTrue($listing->collects_personal_data);
        $this->assertSame('Birthday for a gift', $listing->personal_data_details);
        $this->assertFalse($listing->has_ads);
        $this->assertFalse($listing->age_restricted);
        $this->assertSame($this->owner->id, $listing->updated_by);

        $this->get(StoreListingPage::getUrl())->assertOk()->assertSee('Last updated')->assertSee('by Owner');
        $this->completeCriticalSetup($this->tenant);
        $this->get(Setup::getUrl())->assertOk()->assertSee('Last updated')->assertSee('Edit store listing');
    }

    public function test_a_no_answer_clears_its_details(): void
    {
        $service = app(StoreListings::class);
        $service->save($this->tenant, $this->owner, ['collects_personal_data' => true, 'personal_data_details' => 'Birthdays']);
        $service->save($this->tenant, $this->owner, ['collects_personal_data' => false, 'personal_data_details' => 'Birthdays']);

        $this->assertFalse(StoreListing::sole()->collects_personal_data);
        $this->assertNull(StoreListing::sole()->personal_data_details);
    }

    public function test_the_stores_limits_are_checked(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->fillForm([
                'name' => ['en' => str_repeat('a', 31)],
                'subtitle' => ['en' => str_repeat('a', 31)],
                'short_description' => ['en' => str_repeat('a', 81)],
                'description' => ['en' => str_repeat('a', 4001)],
                'keywords' => ['en' => str_repeat('a', 101)],
                'apple_category' => 'GAMES',
                'support_email' => 'not an email',
                'support_url' => 'http://acme.test',
                'privacy_url' => 'javascript:alert(1)',
            ])
            ->call('save')
            ->assertHasFormErrors([
                'name.en' => 'max',
                'subtitle.en' => 'max',
                'short_description.en' => 'max',
                'description.en' => 'max',
                'keywords.en' => 'max',
                'apple_category',
                'support_email' => 'email',
                'support_url' => 'starts_with',
                'privacy_url',
            ]);

        $this->assertSame(0, StoreListing::count());
    }

    public function test_exactly_at_the_limits_saves(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->fillForm([
                'name' => ['en' => str_repeat('a', 30)],
                'subtitle' => ['en' => str_repeat('a', 30)],
                'short_description' => ['en' => str_repeat('a', 80)],
                'description' => ['en' => str_repeat('a', 4000)],
                'keywords' => ['en' => str_repeat('a', 100)],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(4000, mb_strlen(StoreListing::sole()->description['en']));
    }

    public function test_an_editor_cannot_save_through_the_component(): void
    {
        $this->actingAs($this->member('editor'));

        Livewire::test(StoreListingPage::class)->assertForbidden();
        $this->assertSame(0, StoreListing::count());
    }

    // ---- Pictures ----

    public function test_screenshots_of_the_right_size_are_stored_privately(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->set('data.uploads.iphone_69', [self::png(1320, 2868), self::png(2868, 1320)])
            ->set('data.uploads.android_phone', [self::jpeg(1080, 1920)])
            ->set('data.uploads.feature_graphic', self::png(1024, 500))
            ->call('save')
            ->assertHasNoFormErrors();

        $assets = StoreListingAsset::orderBy('id')->get();
        $this->assertSame(['iphone_69', 'iphone_69', 'android_phone', 'feature_graphic'], $assets->map(fn ($asset) => $asset->kind->value)->all());
        $this->assertSame(['image/png', 'image/png', 'image/jpeg', 'image/png'], $assets->pluck('mime')->all());
        $this->assertSame([1, 2], $assets->where('kind', StoreAssetKind::Iphone69)->pluck('position')->values()->all());

        foreach ($assets as $asset) {
            $this->assertStringStartsWith("store-listings/{$this->tenant->id}/", $asset->path);
            Storage::disk('local')->assertExists($asset->path);
            Storage::disk('public')->assertMissing($asset->path);
        }

        // "Last updated" moves on with pictures alone.
        $this->assertNotNull(StoreListing::sole()->updated_at);
    }

    public function test_pictures_that_do_not_fit_are_refused_with_the_size_we_need(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->set('data.uploads.iphone_69', [self::png(1000, 2000)])
            ->call('save')
            ->assertHasFormErrors(['uploads.iphone_69'])
            ->assertSee('1320 × 2868')
            ->assertSee('This one is 1000 × 2000 px.');

        Livewire::test(StoreListingPage::class)
            ->set('data.uploads.feature_graphic', self::png(1024, 512))
            ->call('save')
            ->assertHasFormErrors(['uploads.feature_graphic'])
            ->assertSee('exactly 1024 × 500 px');

        $this->assertSame(0, StoreListingAsset::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_checks_read_the_files_bytes(): void
    {
        $kind = StoreAssetKind::AndroidPhone;
        $fake = UploadedFile::fake()->createWithContent('shot.png', '<html><script>alert(1)</script></html>');
        $svg = UploadedFile::fake()->createWithContent('shot.png', '<svg xmlns="http://www.w3.org/2000/svg" width="1080" height="1920"></svg>');
        $alpha = self::png(1080, 1920, 'alpha');
        $tooLong = self::png(500, 1200);
        $tooSmall = self::png(300, 500);
        $tooBig = UploadedFile::fake()->createWithContent('big.png', AppAssetsSettingsTest::png(1080, 1920).str_repeat("\0", StoreAssetKind::MAX_KB * 1024));

        $this->assertStringContainsString("isn't a PNG or JPEG", StoreListingAssets::inspect($fake, $kind)[0]);
        $this->assertStringContainsString("isn't a PNG or JPEG", StoreListingAssets::inspect($svg, $kind)[0]);
        $this->assertStringContainsString('transparency', StoreListingAssets::inspect($alpha, $kind)[0]);
        $this->assertStringContainsString('twice as long', StoreListingAssets::inspect($tooLong, $kind)[0]);
        $this->assertStringContainsString('between 320 and 3840 px', StoreListingAssets::inspect($tooSmall, $kind)[0]);
        $this->assertStringContainsString('larger than 8 MB', StoreListingAssets::inspect($tooBig, $kind)[0]);
        $this->assertNull(StoreListingAssets::inspect(self::png(1080, 1920), $kind)[0]);
        $this->assertNull(StoreListingAssets::inspect(self::jpeg(1920, 1080), $kind)[0]);

        // iPad and the 6.5" iPhone take only their own sizes.
        $this->assertNull(StoreListingAssets::inspect(self::png(2048, 2732), StoreAssetKind::Ipad13)[0]);
        $this->assertNotNull(StoreListingAssets::inspect(self::png(1320, 2868), StoreAssetKind::Ipad13)[0]);
        $this->assertNull(StoreListingAssets::inspect(self::png(2778, 1284), StoreAssetKind::Iphone65)[0]);
    }

    public function test_each_size_holds_at_most_what_the_store_takes(): void
    {
        $this->asset();
        StoreListingAssets::add($this->tenant, StoreAssetKind::FeatureGraphic, [self::png(1024, 500)]);
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->set('data.uploads.feature_graphic', self::png(1024, 500))
            ->call('save')
            ->assertHasErrors(['data.uploads.feature_graphic'])
            ->assertSee('Remove one to add another.');

        $nine = array_map(fn () => self::png(1320, 2868), range(1, 9));
        StoreListingAssets::add($this->tenant, StoreAssetKind::Iphone69, $nine);
        $this->assertSame(10, StoreListingAsset::where('kind', 'iphone_69')->count());

        $this->expectExceptionMessage('iPhone 6.9" screenshots: up to 10.');
        StoreListingAssets::add($this->tenant, StoreAssetKind::Iphone69, [self::png(1320, 2868)]);
    }

    public function test_pictures_are_served_only_to_staff_and_the_clients_owner_and_admins(): void
    {
        $asset = $this->asset();
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);

        $this->actingAs($this->owner)->get($asset->url())->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($this->member('admin'))->get($asset->url())->assertOk();
        $this->actingAs($this->makeStaff())->get($asset->url())->assertOk();
        $this->actingAs($this->member('editor'))->get($asset->url())->assertNotFound();
        $this->actingAs($this->makeClient($other))->get($asset->url())->assertNotFound();
    }

    public function test_guests_never_get_a_picture(): void
    {
        $asset = $this->asset();

        $this->get($asset->url())->assertNotFound();
    }

    public function test_the_owner_removes_a_picture_but_never_another_clients(): void
    {
        $mine = $this->asset();
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $theirs = $this->asset(tenant: $other);
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->assertSee($mine->url())
            ->call('removeAsset', $theirs->id)
            ->call('removeAsset', $mine->id)
            ->assertNotified('Picture removed');

        $this->assertModelMissing($mine);
        Storage::disk('local')->assertMissing($mine->path);
        $this->assertModelExists($theirs);
        Storage::disk('local')->assertExists($theirs->path);
    }

    // ---- Staff: summary and exports ----

    private function filledListing(): void
    {
        app(StoreListings::class)->save($this->tenant, $this->owner, [
            'name' => ['en' => 'Acme', 'ar' => 'أكمي'],
            'subtitle' => ['en' => 'Flowers, same day'],
            'short_description' => ['en' => 'Order flowers in seconds.'],
            'description' => ['en' => 'Fresh flowers.', 'ar' => 'زهور طازجة'],
            'keywords' => ['en' => 'flowers,gifts'],
            'apple_category' => 'SHOPPING',
            'google_category' => 'BEAUTY',
            'support_email' => 'help@acme.test',
            'support_url' => 'https://acme.test/contact',
            'privacy_url' => 'https://acme.test/privacy',
            'marketing_url' => 'https://acme.test',
            'collects_personal_data' => false,
            'has_ads' => false,
            'age_restricted' => true,
            'age_restriction_details' => 'Wine, 21+',
        ]);
    }

    public function test_staff_see_a_read_only_summary(): void
    {
        $this->filledListing();
        $this->asset();
        $this->actingAs($this->makeStaff());

        Livewire::test(ClientStoreListing::class, ['record' => $this->tenant->getRouteKey()])
            ->assertSee(['Acme', 'أكمي', 'Flowers, same day', 'Shopping', 'Beauty', 'help@acme.test', 'Yes: Wine, 21+', 'Last updated'])
            ->assertSee(StoreListingAsset::sole()->url())
            ->assertDontSee('removeAsset')
            ->assertActionVisible('downloadPictures');
    }

    public function test_the_text_export_per_store(): void
    {
        $this->filledListing();
        $this->actingAs($this->makeStaff());

        $apple = $this->get(route('store-listing.export', ['tenant' => $this->tenant->id, 'store' => 'app-store', 'format' => 'txt']))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="acme-app-store.txt"')
            ->getContent();

        $this->assertStringContainsString('App Store listing for Acme', $apple);
        $this->assertStringContainsString('Category: Shopping', $apple);
        $this->assertStringContainsString("=== English (en-US) ===\n\nApp name (max 30):\nAcme\n\nSubtitle (max 30):\nFlowers, same day", $apple);
        $this->assertStringContainsString("=== العربية (ar-SA) ===\n\nApp name (max 30):\nأكمي\n\nSubtitle (max 30):\n(empty: YottoCode writes it)", $apple);
        $this->assertStringContainsString('Keywords (max 100):', $apple);
        $this->assertStringNotContainsString('Short description', $apple);
        $this->assertStringContainsString('Age restrictions: Yes (Wine, 21+)', $apple);

        $google = $this->get(route('store-listing.export', ['tenant' => $this->tenant->id, 'store' => 'google-play', 'format' => 'txt']))->assertOk()->getContent();
        $this->assertStringContainsString('Category: Beauty', $google);
        $this->assertStringContainsString("Short description (max 80):\nOrder flowers in seconds.", $google);
        $this->assertStringNotContainsString('Subtitle', $google);
        $this->assertStringNotContainsString('Keywords', $google);
    }

    public function test_the_fastlane_export_per_store(): void
    {
        $this->filledListing();
        $this->actingAs($this->makeStaff());

        $apple = $this->get(route('store-listing.export', ['tenant' => $this->tenant->id, 'store' => 'app-store', 'format' => 'json']))->assertOk()->json();

        $this->assertSame('app-store', $apple['store']);
        $this->assertSame([
            'metadata/en-US/name.txt' => 'Acme',
            'metadata/en-US/subtitle.txt' => 'Flowers, same day',
            'metadata/en-US/keywords.txt' => 'flowers,gifts',
            'metadata/en-US/description.txt' => 'Fresh flowers.',
            'metadata/en-US/support_url.txt' => 'https://acme.test/contact',
            'metadata/en-US/marketing_url.txt' => 'https://acme.test',
            'metadata/en-US/privacy_url.txt' => 'https://acme.test/privacy',
            'metadata/ar-SA/name.txt' => 'أكمي',
            'metadata/ar-SA/description.txt' => 'زهور طازجة',
            'metadata/ar-SA/support_url.txt' => 'https://acme.test/contact',
            'metadata/ar-SA/marketing_url.txt' => 'https://acme.test',
            'metadata/ar-SA/privacy_url.txt' => 'https://acme.test/privacy',
            'metadata/primary_category.txt' => 'SHOPPING',
        ], $apple['files']);
        $this->assertSame('help@acme.test', $apple['notes']['support_email']);

        $google = $this->get(route('store-listing.export', ['tenant' => $this->tenant->id, 'store' => 'google-play', 'format' => 'json']))->assertOk()->json();
        $this->assertSame([
            'metadata/android/en-US/title.txt' => 'Acme',
            'metadata/android/en-US/short_description.txt' => 'Order flowers in seconds.',
            'metadata/android/en-US/full_description.txt' => 'Fresh flowers.',
            'metadata/android/ar/title.txt' => 'أكمي',
            'metadata/android/ar/full_description.txt' => 'زهور طازجة',
        ], $google['files']);
        $this->assertSame('BEAUTY', $google['notes']['category']);
    }

    public function test_an_unfilled_listing_exports_what_we_know(): void
    {
        $this->settings($this->tenant, ['basic' => ['app_name' => 'Acme'], 'contact' => ['email' => 'hello@acme.test']]);
        $this->actingAs($this->makeStaff());

        $text = $this->get(route('store-listing.export', ['tenant' => $this->tenant->id, 'store' => 'app-store', 'format' => 'txt']))->assertOk()->getContent();

        $this->assertStringContainsString("App name (max 30):\nAcme", $text);
        $this->assertStringContainsString('Support email: hello@acme.test', $text);
        $this->assertStringContainsString('Category: (empty: YottoCode writes it)', $text);
    }

    /** @return array<string, string> entry name => contents */
    private function zipEntries(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $entries = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        ksort($entries);

        return $entries;
    }

    public function test_staff_download_the_pictures_as_fastlane_folders(): void
    {
        $first = $this->asset();
        $this->asset();
        StoreListingAssets::add($this->tenant, StoreAssetKind::Iphone65, [self::png(1242, 2688)]);
        StoreListingAssets::add($this->tenant, StoreAssetKind::Ipad13, [self::png(2048, 2732)]);
        StoreListingAssets::add($this->tenant, StoreAssetKind::AndroidPhone, [self::png(1080, 1920), self::jpeg(1080, 1920)]);
        StoreListingAssets::add($this->tenant, StoreAssetKind::FeatureGraphic, [self::png(1024, 500)]);
        $this->actingAs($this->makeStaff());

        $response = $this->get(route('store-listing.zip', ['tenant' => $this->tenant->id]))->assertOk()->assertDownload('acme-store-pictures.zip');
        $entries = $this->zipEntries($response->baseResponse->getFile()->getPathname());

        $this->assertSame([
            'metadata/android/en-US/images/featureGraphic.png',
            'metadata/android/en-US/images/phoneScreenshots/01.png',
            'metadata/android/en-US/images/phoneScreenshots/02.jpg',
            'screenshots/en-US/APP_IPAD_PRO_3GEN_129_01.png',
            'screenshots/en-US/APP_IPHONE_65_01.png',
            'screenshots/en-US/APP_IPHONE_67_01.png',
            'screenshots/en-US/APP_IPHONE_67_02.png',
        ], array_keys($entries));
        // The files themselves, byte for byte, in their order.
        $this->assertSame(Storage::disk('local')->get($first->path), $entries['screenshots/en-US/APP_IPHONE_67_01.png']);
    }

    public function test_the_zip_uses_the_default_languages_locale_per_store(): void
    {
        $this->tenant->forceFill(['default_language' => 'ar'])->save();
        $this->asset();
        StoreListingAssets::add($this->tenant, StoreAssetKind::AndroidPhone, [self::png(1080, 1920)]);
        $this->actingAs($this->makeStaff());

        $response = $this->get(route('store-listing.zip', ['tenant' => $this->tenant->id]))->assertOk();

        $this->assertSame(
            ['metadata/android/ar/images/phoneScreenshots/01.png', 'screenshots/ar-SA/APP_IPHONE_67_01.png'],
            array_keys($this->zipEntries($response->baseResponse->getFile()->getPathname())),
        );
    }

    public function test_the_page_reads_the_pictures_once_per_render(): void
    {
        $this->asset();
        $this->actingAs($this->owner);
        $component = Livewire::test(StoreListingPage::class);

        DB::enableQueryLog();
        $component->call('$refresh');
        $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from "store_listing_assets"'));

        $this->assertCount(1, $reads);
    }

    public function test_no_pictures_no_zip(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(route('store-listing.zip', ['tenant' => $this->tenant->id]))->assertNotFound();
    }

    // ---- Staff bell ----

    private function staffBells(User $staff): int
    {
        return $staff->notifications()->where('data->title', 'like', 'Store listing changed%')->count();
    }

    public function test_no_bell_before_the_app_is_submitted(): void
    {
        $staff = $this->makeStaff();

        app(StoreListings::class)->save($this->tenant, $this->owner, ['name' => ['en' => 'Acme']]);
        $this->asset();

        $this->assertSame(0, $this->staffBells($staff));
    }

    public function test_after_submitting_a_change_rings_once_per_hour(): void
    {
        $staff = $this->makeStaff();
        $this->tenant->update(['name' => 'Acme <b>Bold</b>']);
        $this->submitted();
        $service = app(StoreListings::class);

        $service->save($this->tenant->fresh(), $this->owner, ['name' => ['en' => 'Acme']]);
        $service->save($this->tenant->fresh(), $this->owner, ['name' => ['en' => 'Acme 2']]);
        $this->asset();
        $this->assertSame(1, $this->staffBells($staff));

        $notification = $staff->notifications()->sole();
        $this->assertSame('Store listing changed: Acme &lt;b&gt;Bold&lt;/b&gt;', $notification->data['title']);
        $this->assertStringContainsString(TenantResource::getUrl('store-listing', ['record' => $this->tenant], panel: 'admin'), json_encode($notification->data, JSON_UNESCAPED_SLASHES));

        // Saving without a change rings nothing; an hour later a change rings again.
        $this->travel(61)->minutes();
        $service->save($this->tenant->fresh(), $this->owner, ['name' => ['en' => 'Acme 2']]);
        $this->assertSame(1, $this->staffBells($staff));

        $service->save($this->tenant->fresh(), $this->owner, ['name' => ['en' => 'Acme 3']]);
        $this->assertSame(2, $this->staffBells($staff));
    }

    public function test_the_bell_comes_from_the_page_too(): void
    {
        Notification::fake();
        $staff = $this->makeStaff();
        $this->submitted();
        $this->actingAs($this->owner);

        Livewire::test(StoreListingPage::class)
            ->fillForm(['subtitle' => ['en' => 'Flowers']])
            ->call('save')
            ->assertHasNoFormErrors();

        Notification::assertSentToTimes($staff, DatabaseNotification::class, 1);
    }

    // ---- Store reset ----

    public function test_a_store_reset_keeps_the_listing_and_its_pictures(): void
    {
        $this->filledListing();
        $asset = $this->asset();

        app(ClientStoreReset::class)->reset($this->tenant->fresh(), $this->owner);

        $this->assertSame(['en' => 'Acme', 'ar' => 'أكمي'], StoreListing::sole()->name);
        $this->assertModelExists($asset);
        Storage::disk('local')->assertExists($asset->path);
        $this->assertTrue(Str::startsWith($asset->path, 'store-listings/'));
    }
}
