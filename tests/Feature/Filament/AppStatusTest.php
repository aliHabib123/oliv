<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Filament\Pages\YourApp;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Widgets\ClientAppStatus;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppStatusChanged;
use App\Services\AppStatusChanger;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 5.3: staff set the client's app status on the Client form; the client sees it on their
 * Overview and their owner gets a queued email in the client's default language on every change.
 */
class AppStatusTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
    }

    private function asStaff(): Testable
    {
        $this->actingAs($this->makeStaff());

        return Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()]);
    }

    private static function change(): TestAction
    {
        return TestAction::make('changeAppStatus')->schemaComponent('app-status.app-status-actions', 'form');
    }

    private function arabicClient(): void
    {
        $this->tenant->update([
            'languages' => [['code' => 'ar', 'name' => 'العربية'], ['code' => 'en', 'name' => 'English']],
            'default_language' => 'ar',
        ]);
    }

    public function test_new_and_existing_clients_start_at_setting_up(): void
    {
        $this->assertSame(AppStatus::SettingUp, $this->tenant->appStatus());
        $this->assertSame('setting_up', $this->tenant->fresh()->getRawOriginal('app_status'));

        // A row written without the column (as existing clients were) gets the default too.
        $id = DB::table('tenants')->insertGetId(['name' => 'Old', 'app_key' => 'old-key', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(AppStatus::SettingUp, Tenant::find($id)->app_status);
    }

    public function test_the_status_is_not_mass_assignable(): void
    {
        $this->tenant->update(['app_status' => 'live', 'app_status_reason' => 'x']);

        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
        $this->assertNull($this->tenant->fresh()->app_status_reason);
    }

    public function test_staff_change_the_status_and_the_owner_gets_a_queued_email(): void
    {
        Notification::fake();
        $admin = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Admin', 'email' => 'admin@acme.test', 'password' => 'secret']);
        $admin->assignRole('admin');

        $this->asStaff()
            ->assertSee('App status')
            ->callAction(self::change(), ['platform' => 'both', 'status' => 'building'])
            ->assertHasNoFormErrors()
            ->assertNotified('Status saved');

        $this->tenant->refresh();
        $this->assertSame(AppStatus::Building, $this->tenant->app_status);
        $this->assertNotNull($this->tenant->app_status_changed_at);

        Notification::assertSentTo($this->owner, AppStatusChanged::class, fn (AppStatusChanged $mail, array $channels, object $notifiable, ?string $locale): bool => $mail->status === AppStatus::Building
            && $mail->reason === null
            && $channels === ['mail']
            && $locale === 'en');
        Notification::assertNotSentTo($admin, AppStatusChanged::class);
        Notification::assertCount(1);
        $this->assertInstanceOf(ShouldQueue::class, new AppStatusChanged(AppStatus::Building, null, 'Acme'));
    }

    public function test_the_email_goes_on_the_queue(): void
    {
        Queue::fake();

        app(AppStatusChanger::class)->change($this->tenant, AppStatus::Reviewing);

        Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof AppStatusChanged
            && $job->notifiables->first()->is($this->owner));
    }

    public function test_saving_without_a_change_sends_nothing(): void
    {
        Notification::fake();
        app(AppStatusChanger::class)->change($this->tenant, AppStatus::Building);
        Notification::assertCount(1);

        $this->asStaff()
            ->set('data.name', 'Acme Store')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Acme Store', $this->tenant->fresh()->name);
        $this->assertFalse(app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::Building));
        Notification::assertCount(1);
    }

    public function test_needs_your_action_requires_a_reason_and_the_email_includes_it(): void
    {
        Notification::fake();

        $this->asStaff()
            ->callAction(self::change(), ['platform' => 'both', 'status' => 'needs_action'])
            ->assertHasFormErrors(['reason' => 'required']);

        Notification::assertNothingSent();
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());

        $this->asStaff()
            ->callAction(self::change(), ['platform' => 'both', 'status' => 'needs_action', 'reason' => 'Send us your Apple developer account invite.'])
            ->assertHasNoFormErrors();

        $this->assertSame('Send us your Apple developer account invite.', $this->tenant->fresh()->app_status_reason);

        Notification::assertSentTo($this->owner, AppStatusChanged::class, function (AppStatusChanged $mail) {
            $html = (string) $mail->toMail($this->owner)->render();

            return $mail->reason === 'Send us your Apple developer account invite.'
                && str_contains($html, 'What we need from you:')
                && str_contains($html, 'Send us your Apple developer account invite.')
                && str_contains($html, 'Hi Owner,');
        });

        // A new reason is news for the client; moving on drops the reason.
        $this->assertTrue(app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::NeedsAction, 'Accept the Google Play invite.'));
        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 2);
        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::Building, 'ignored');
        $this->assertNull($this->tenant->fresh()->app_status_reason);
    }

    public function test_the_email_is_in_the_clients_default_language(): void
    {
        Notification::fake();
        $this->arabicClient();

        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::NeedsAction, 'أرسل لنا دعوة حساب مطوّري Apple.');

        Notification::assertSentTo($this->owner, AppStatusChanged::class, function (AppStatusChanged $mail, array $channels, object $notifiable, ?string $locale) {
            $this->assertSame('ar', $locale);

            $message = $mail->toMail($this->owner);
            $html = (string) $message->render();

            $this->assertSame('حالة تطبيقك الآن: بانتظار إجراء منك', $message->subject);
            $this->assertStringContainsString('dir="rtl"', $html);
            $this->assertStringContainsString('مرحبًا Owner،', $html);
            $this->assertStringContainsString('ما نحتاجه منك:', $html);
            $this->assertStringContainsString('أرسل لنا دعوة حساب مطوّري Apple.', $html);
            $this->assertStringContainsString('تابِع تطبيقك', $html);
            $this->assertStringNotContainsString('Your app', $html);

            return true;
        });
    }

    public function test_the_email_names_the_support_address_and_replies_go_to_it(): void
    {
        Notification::fake();
        config(['yottocode.support_email' => 'help@example.test']);

        app(AppStatusChanger::class)->change($this->tenant, AppStatus::Building);

        Notification::assertSentTo($this->owner, AppStatusChanged::class, function (AppStatusChanged $mail) {
            $message = $mail->toMail($this->owner);
            $html = (string) $message->render();

            $this->assertSame([['help@example.test', null]], $message->replyTo);
            // The mail theme inlines styles into the link, so match around them.
            $this->assertMatchesRegularExpression('~If you have any questions, email us at <a href="mailto:help@example\\.test"[^>]*>help@example\\.test</a> or reply to this email\\.~', $html);
            $this->assertStringNotContainsString(':email', $html);

            return true;
        });
    }

    public function test_the_arabic_email_names_the_support_address_too(): void
    {
        Notification::fake();
        $this->arabicClient();
        config(['yottocode.support_email' => 'help@example.test']);

        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::Building);

        Notification::assertSentTo($this->owner, AppStatusChanged::class, function (AppStatusChanged $mail) {
            $message = $mail->toMail($this->owner);
            $html = (string) $message->render();

            $this->assertSame([['help@example.test', null]], $message->replyTo);
            $this->assertMatchesRegularExpression('~فراسلنا على <a href="mailto:help@example\\.test"[^>]*>help@example\\.test</a> أو ردّ على هذه الرسالة\\.~u', $html);

            return true;
        });
    }

    /** Unset or empty (YOTTOCODE_SUPPORT_EMAIL=) both give info@yottocode.com: an empty reply-to would stop the email. */
    #[DataProvider('supportEmailEnv')]
    public function test_the_support_address_defaults_to_info_at_yottocode(?string $env, string $expected): void
    {
        $saved = [$_ENV['YOTTOCODE_SUPPORT_EMAIL'] ?? null, $_SERVER['YOTTOCODE_SUPPORT_EMAIL'] ?? null];

        try {
            if ($env === null) {
                unset($_ENV['YOTTOCODE_SUPPORT_EMAIL'], $_SERVER['YOTTOCODE_SUPPORT_EMAIL']);
            } else {
                $_ENV['YOTTOCODE_SUPPORT_EMAIL'] = $_SERVER['YOTTOCODE_SUPPORT_EMAIL'] = $env;
            }

            $this->assertSame($expected, (require config_path('yottocode.php'))['support_email']);
        } finally {
            foreach (['_ENV' => $saved[0], '_SERVER' => $saved[1]] as $global => $value) {
                if ($value === null) {
                    unset($GLOBALS[$global]['YOTTOCODE_SUPPORT_EMAIL']);
                } else {
                    $GLOBALS[$global]['YOTTOCODE_SUPPORT_EMAIL'] = $value;
                }
            }
        }

        $this->assertStringContainsString('YOTTOCODE_SUPPORT_EMAIL=info@yottocode.com', file_get_contents(base_path('.env.example')));
    }

    /** @return array<string, array{string|null, string}> */
    public static function supportEmailEnv(): array
    {
        return [
            'unset' => [null, 'info@yottocode.com'],
            'empty' => ['', 'info@yottocode.com'],
            'set' => ['help@example.test', 'help@example.test'],
        ];
    }

    public function test_an_unsupported_or_regional_default_language_falls_back_sensibly(): void
    {
        $this->tenant->update(['languages' => [['code' => 'ar-AE', 'name' => 'العربية']], 'default_language' => 'ar-AE']);
        $this->assertSame('ar', AppStatusChanger::emailLocale($this->tenant->fresh()));

        $this->assertSame('en', AppStatusChanger::emailLocale(Tenant::create(['name' => 'New', 'status' => 'active'])));
    }

    public function test_every_status_has_english_and_arabic_words(): void
    {
        foreach (AppStatus::cases() as $status) {
            foreach (['en', 'ar'] as $locale) {
                $this->assertStringNotContainsString('app_status.', $status->label($locale));
                $this->assertStringNotContainsString('app_status.', $status->description($locale));
            }

            $this->assertNotSame($status->label('en'), $status->label('ar'));
        }
    }

    public function test_clients_see_the_status_on_their_overview_but_cannot_change_it(): void
    {
        Notification::fake();
        app(AppStatusChanger::class)->change($this->tenant, AppStatus::NeedsAction, 'Send us your Apple developer account invite.');

        $this->actingAs($this->owner);
        $this->get('/admin')
            ->assertOk()
            ->assertSeeLivewire(ClientAppStatus::class)
            ->assertSee('Your app')
            ->assertSee('Needs your action')
            ->assertSee('What we need from you')
            ->assertSee('Send us your Apple developer account invite.')
            ->assertSee('Track your app');

        // Card 10.11: every step, with the store review, is on the "Your app" page.
        $this->get(YourApp::getUrl())->assertOk()->assertSee('In store review')->assertSee('Send us your Apple developer account invite.');

        // The owner's own Client page has no status control, and posted state is dropped.
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertDontSee('What the client needs to do');

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->set('data.app_status', 'live')
            ->call('save');

        $this->assertSame(AppStatus::NeedsAction, $this->tenant->fresh()->appStatus());
        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);
    }

    public function test_the_current_step_is_marked_on_the_your_app_page_and_the_overview_counts_it(): void
    {
        Notification::fake();
        app(AppStatusChanger::class)->change($this->tenant, AppStatus::Building);
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSee('Building')
            ->assertSeeHtml('data-status="building"')
            ->assertSeeHtml('aria-current="step"');
        Livewire::test(ClientAppStatus::class)
            ->assertSeeHtml('data-status="building"')
            ->assertSee('Step 4 of 9');
    }

    public function test_staff_see_the_section_and_the_column_but_not_the_client_widget(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin')->assertOk()->assertDontSeeLivewire(ClientAppStatus::class);
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertSee('App status')
            ->assertSee('Change status')
            ->assertSee('their owner gets an email');
        $this->get(TenantResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Setting up');
    }
}
