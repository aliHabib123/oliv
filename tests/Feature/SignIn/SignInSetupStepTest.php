<?php

namespace Tests\Feature\SignIn;

use App\Filament\Pages\Settings\SignInOptions;
use App\Filament\Pages\Setup;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 8.12: "Google and Apple sign-in" is a before-publish Setup step. Done once Sign-in options is
 * finished for the sign-in the store has: the store's own (its client id saved) or ours (saved, with
 * every id, and Apple whenever Google is on).
 */
class SignInSetupStepTest extends TestCase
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
        $this->setUpPortal();
        $this->holdOnSetup();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
    }

    /** @return array{0: SetupStatus, 1: ?string} */
    private function step(): array
    {
        SetupChecklist::forget($this->tenant->id);
        $step = collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('key', 'sign_in');

        return [$step['status'], $step['missing']];
    }

    private function signIn(array $values): SignInSettings
    {
        $settings = SignInSettings::for($this->tenant)->forceFill($values);
        $settings->save();

        return $settings;
    }

    public function test_it_is_a_before_publish_step(): void
    {
        $this->assertContains('sign_in', SetupChecklist::BEFORE_PUBLISH);
        $this->assertNotContains('sign_in', SetupChecklist::CRITICAL);

        $this->completeSetup($this->tenant);
        SignInSettings::where('tenant_id', $this->tenant->id)->delete();
        SetupChecklist::forget($this->tenant->id);
        $this->assertFalse(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));

        $this->chooseSignIn($this->tenant);
        SetupChecklist::forget($this->tenant->id);
        $this->assertTrue(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));
    }

    public function test_not_checked_yet_is_to_do(): void
    {
        $this->assertSame(SetupStatus::ToDo, $this->step()[0]);
    }

    public function test_the_store_sign_in_is_done_once_its_client_id_is_saved(): void
    {
        $this->signIn(['store_hosted_sign_in' => true, 'store_checked_at' => now()]);
        [$status, $missing] = $this->step();
        $this->assertSame(SetupStatus::ToDo, $status);
        $this->assertStringContainsString('client ID', $missing);

        $this->signIn(['store_client_id' => 'shp_6f1c2a7e', 'saved_at' => now()]);
        $this->assertSame(SetupStatus::Done, $this->step()[0]);
    }

    public function test_our_sign_in_is_done_once_saved_complete(): void
    {
        $this->signIn(['store_hosted_sign_in' => false, 'store_checked_at' => now()]);
        $this->assertSame(SetupStatus::ToDo, $this->step()[0]);

        // Saved with neither: email sign-in only is a choice.
        $settings = $this->signIn(['saved_at' => now()]);
        $this->assertSame(SetupStatus::Done, $this->step()[0]);

        // Google without Apple (e.g. saved before a rule change) needs attention.
        $this->signIn([
            'google_enabled' => true,
            'google_ios_client_id' => '1-a.apps.googleusercontent.com',
            'google_android_client_id' => '1-b.apps.googleusercontent.com',
            'google_web_client_id' => '1-c.apps.googleusercontent.com',
        ]);
        [$status, $missing] = $this->step();
        $this->assertSame(SetupStatus::NeedsAttention, $status);
        $this->assertStringContainsString('Sign in with Apple', $missing);

        $settings->refresh()->forceFill(['apple_enabled' => true, 'apple_services_id' => 'com.acme.app.signin', 'apple_team_id' => 'A1B2C3D4E5', 'apple_key_id' => 'F6G7H8J9K0', 'android_package' => 'com.acme.app'])->save();
        [$status, $missing] = $this->step();
        $this->assertSame(SetupStatus::NeedsAttention, $status);
        $this->assertStringContainsString('Apple private key', $missing);

        $settings->apple_private_key = "-----BEGIN PRIVATE KEY-----\nkey\n-----END PRIVATE KEY-----\n";
        $settings->save();
        $this->assertSame(SetupStatus::Done, $this->step()[0]);
    }

    public function test_a_store_that_moves_to_its_own_sign_in_needs_the_client_id(): void
    {
        $this->signIn(['store_hosted_sign_in' => false, 'saved_at' => now()]);
        $this->assertSame(SetupStatus::Done, $this->step()[0]);

        $this->signIn(['store_hosted_sign_in' => true]);
        $this->assertSame(SetupStatus::ToDo, $this->step()[0]);
    }

    public function test_the_setup_page_links_to_sign_in_options(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Google and Apple sign-in')
            ->assertSee('data-step="sign_in" data-state="to_do"', false)
            ->assertSee(SignInOptions::getUrl(), false)
            ->assertSee('Set up sign-in');
    }
}
