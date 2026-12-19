<?php

namespace Tests\Feature\Filament;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Pages\Messages;
use App\Filament\Pages\Setup;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\ClientMessages;
use App\Filament\Widgets\ClientAppStatus;
use App\Jobs\SendMessageDigest;
use App\Models\AppStatusEvent;
use App\Models\ClientMessage;
use App\Models\ClientMessageAttachment;
use App\Models\ClientRequest;
use App\Models\ClientThread;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\NewMessages;
use App\Notifications\StaffEmail;
use App\Services\Apps\AppsBoard;
use App\Services\AppStatusChanger;
use App\Services\Messages\ClientRequests;
use App\Services\Messages\MessageAttachments;
use App\Services\Messages\MessageThread;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\MovesAppToStore;
use Tests\TestCase;

/**
 * Card 10.6: one message thread per client between the client's team and staff: attachments on
 * the private disk behind an authorized route, unread counts on both sides, one batched email per
 * side, staff's requests for information and how they move the platforms' statuses.
 */
class MessagesTest extends TestCase
{
    use MakesPortalUsers;
    use MovesAppToStore;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private Tenant $tenant;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(MessageAttachments::DISK);
        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
        $this->staff = $this->makeStaff();
    }

    private function thread(): MessageThread
    {
        return app(MessageThread::class);
    }

    private function requests(): ClientRequests
    {
        return app(ClientRequests::class);
    }

    private static function png(string $name = 'icon.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, AppAssetsSettingsTest::png(8, 8));
    }

    private static function pdf(string $name = 'brief.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }

    private function staffPage(): Testable
    {
        $this->actingAs($this->staff);

        return Livewire::test(ClientMessages::class, ['record' => $this->tenant->getRouteKey()]);
    }

    private function platform(AppPlatform $platform): AppStatus
    {
        return $this->tenant->fresh()->platforms()[$platform->value]->status;
    }

    // ---- Pages and roles ----

    public function test_every_client_role_reads_and_writes_their_thread(): void
    {
        Queue::fake();

        foreach (['owner', 'admin', 'editor'] as $role) {
            $user = $this->makeClient($this->tenant);
            $user->syncRoles([$role]);
            $this->actingAs($user);

            Livewire::test(Messages::class)
                ->assertSee('Write to YottoCode')
                ->set('data.body', "Hello from the {$role}")
                ->call('send')
                ->assertNotified('Message sent');
        }

        $this->assertSame(3, ClientMessage::where('tenant_id', $this->tenant->id)->where('from_staff', false)->count());

        $this->actingAs($this->staff);
        $this->staffPage()
            ->assertSee('Hello from the owner')
            ->assertSee('Hello from the editor');
    }

    public function test_the_messages_page_opens_for_the_owner(): void
    {
        $this->actingAs($this->owner);
        $this->get(Messages::getUrl())->assertOk()->assertSee('Write to YottoCode');
    }

    public function test_staff_see_messages_as_a_tab_on_the_client(): void
    {
        $this->actingAs($this->staff);
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertSee(ClientMessages::getUrl(['record' => $this->tenant]), false);
    }

    public function test_clients_cannot_open_the_staff_messages_tab(): void
    {
        $this->actingAs($this->owner);
        $this->get(ClientMessages::getUrl(['record' => $this->tenant]))->assertForbidden();
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertDontSee(ClientMessages::getUrl(['record' => $this->tenant]), false);
    }

    public function test_staff_never_get_the_client_messages_page(): void
    {
        $this->actingAs($this->staff);
        $this->get(Messages::getUrl())->assertForbidden();
    }

    public function test_message_text_is_escaped(): void
    {
        Queue::fake();
        $this->thread()->post($this->tenant, $this->owner, '<script>alert("x")</script><img src=x onerror=alert(1)>');
        $this->actingAs($this->staff);

        $this->get(ClientMessages::getUrl(['record' => $this->tenant]))->assertOk()
            ->assertDontSee('<script>alert("x")</script>', false)
            ->assertDontSee('<img src=x onerror', false)
            ->assertSee('&lt;script&gt;', false);
    }

    // ---- Isolation and attachments ----

    public function test_a_client_never_sees_another_clients_messages_or_files(): void
    {
        Queue::fake();
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $otherOwner = $this->makeClient($other);
        $message = $this->thread()->post($other, $otherOwner, 'Our secret plan', [self::pdf()]);
        $attachment = $message->attachments->first() ?? ClientMessageAttachment::sole();

        $this->actingAs($this->owner);
        $this->get(Messages::getUrl())->assertOk()->assertDontSee('Our secret plan');
        $this->get($attachment->url())->assertNotFound();
        $this->assertContains($this->get(ClientMessages::getUrl(['record' => $other]))->status(), [403, 404]);

        $this->expectException(InvalidArgumentException::class);
        $this->thread()->post($other, $this->owner, 'Let me in');
    }

    public function test_attachments_are_private_and_served_only_to_the_team_and_staff(): void
    {
        Queue::fake();
        $message = $this->thread()->post($this->tenant, $this->owner, 'Our logo', [self::png('logo.png'), self::pdf()]);
        [$image, $pdf] = ClientMessageAttachment::orderBy('id')->get()->all();

        $this->assertSame(['image/png', 'application/pdf'], [$image->mime, $pdf->mime]);
        $this->assertStringStartsWith("client-messages/{$this->tenant->id}/", $image->path);
        Storage::disk(MessageAttachments::DISK)->assertExists([$image->path, $pdf->path]);
        Storage::disk('public')->assertMissing($image->path);

        // Signed out: as if it didn't exist.
        $this->get($image->url())->assertNotFound();

        $this->actingAs($this->owner);
        $this->get($image->url())->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($pdf->url())->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=brief.pdf');

        $this->actingAs($this->staff);
        $this->get($image->url())->assertOk();
        $this->assertSame($message->id, $image->client_message_id);
    }

    public function test_files_are_checked_by_their_contents_and_size(): void
    {
        $fakeImage = UploadedFile::fake()->createWithContent('photo.png', '<html><script>alert(1)</script></html>');
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $tooBig = UploadedFile::fake()->createWithContent('big.pdf', self::PDF.str_repeat('0', MessageAttachments::MAX_KB * 1024));

        foreach ([$fakeImage, $svg] as $file) {
            try {
                $this->thread()->post($this->tenant, $this->owner, 'File', [$file]);
                $this->fail("{$file->getClientOriginalName()} was taken.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('isn\'t an image', $e->getMessage());
            }
        }

        try {
            $this->thread()->post($this->tenant, $this->owner, 'File', [$tooBig]);
            $this->fail('An 11 MB file was taken.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('larger than 10 MB', $e->getMessage());
        }

        $this->assertSame(0, ClientMessage::count(), 'nothing is saved when a file is refused');
        $this->assertSame([], Storage::disk(MessageAttachments::DISK)->allFiles());
    }

    public function test_the_page_sends_files_too(): void
    {
        Queue::fake();
        $this->actingAs($this->owner);

        Livewire::test(Messages::class)
            ->set('data.files', [self::png()])
            ->call('send')
            ->assertNotified('Message sent');

        $this->assertSame('image/png', ClientMessageAttachment::sole()->mime);
    }

    // ---- Unread ----

    public function test_unread_counts_on_both_sides(): void
    {
        Queue::fake();
        $this->thread()->post($this->tenant, $this->owner, 'Question 1');
        $this->thread()->post($this->tenant, $this->owner, 'Question 2');

        $this->actingAs($this->staff);
        $this->assertSame('1', TenantResource::getNavigationBadge(), 'one client with unread messages');
        $this->assertSame(2, ClientMessages::unreadFor($this->tenant));
        $this->staffPage();
        $this->assertNull(TenantResource::getNavigationBadge());

        $this->thread()->post($this->tenant, $this->staff, 'Answer');
        $this->actingAs($this->owner);
        $this->assertSame('1', Messages::getNavigationBadge());
        $this->assertSame(1, ClientThread::for($this->tenant->id)->unreadFor(ClientThread::CLIENT));

        Livewire::test(Messages::class);
        $this->assertNull(Messages::getNavigationBadge());
        $this->assertSame(0, ClientThread::for($this->tenant->id)->unreadFor(ClientThread::STAFF), 'writing marked it read for staff');
    }

    // ---- Email and bell ----

    public function test_the_client_gets_one_email_for_several_messages(): void
    {
        Queue::fake();
        $this->thread()->post($this->tenant, $this->staff, 'First');
        $this->thread()->post($this->tenant, $this->staff, 'Second');
        $this->thread()->post($this->tenant, $this->staff, 'Third', [self::pdf('quote.pdf')]);

        Queue::assertPushed(SendMessageDigest::class, 1);
        Queue::assertPushed(SendMessageDigest::class, fn (SendMessageDigest $job): bool => $job->to === ClientThread::CLIENT && $job->delay !== null);

        Notification::fake();
        (new SendMessageDigest($this->tenant->id, ClientThread::CLIENT))->handle();

        Notification::assertSentToTimes($this->owner, NewMessages::class, 1);
        Notification::assertSentTo($this->owner, NewMessages::class, function (NewMessages $mail): bool {
            $message = $mail->toMail($this->owner);

            return $mail->excerpts === ['First', 'Second', 'Third [quote.pdf]'] && $message->subject === '3 new messages from YottoCode';
        });
        Notification::assertNotSentTo($this->staff, NewMessages::class);

        // Run again: nothing new to tell.
        (new SendMessageDigest($this->tenant->id, ClientThread::CLIENT))->handle();
        Notification::assertSentToTimes($this->owner, NewMessages::class, 1);

        // The next message schedules the next email.
        $this->thread()->post($this->tenant, $this->staff, 'Fourth');
        Queue::assertPushed(SendMessageDigest::class, 2);
    }

    public function test_no_email_when_the_client_read_it_first(): void
    {
        Queue::fake();
        Notification::fake();
        $this->thread()->post($this->tenant, $this->staff, 'Hello');
        $this->actingAs($this->owner);
        $this->get(Messages::getUrl())->assertOk();

        (new SendMessageDigest($this->tenant->id, ClientThread::CLIENT))->handle();
        Notification::assertNothingSent();
    }

    public function test_staff_get_one_email_and_a_bell_for_client_messages(): void
    {
        Queue::fake();
        Notification::fake();
        $this->thread()->post($this->tenant, $this->owner, 'Can you change the splash?');
        $this->thread()->post($this->tenant, $this->owner, 'And the icon?');

        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
        Notification::assertSentTo($this->staff, DatabaseNotification::class, fn (DatabaseNotification $notification): bool => $notification->data['title'] === 'New message from Acme');

        (new SendMessageDigest($this->tenant->id, ClientThread::STAFF))->handle();
        Notification::assertSentTo($this->staff, StaffEmail::class, fn (StaffEmail $mail): bool => $mail->subject === '2 new messages from Acme'
            && $mail->lines === ['"Can you change the splash?"', '"And the icon?"']);
        Notification::assertNotSentTo($this->owner, StaffEmail::class);
    }

    // ---- Requests ----

    public function test_a_request_before_the_app_is_submitted_changes_no_status_and_shows_to_the_client(): void
    {
        Queue::fake();
        Notification::fake();

        $this->staffPage()
            ->callAction('askForInformation', ['kind' => 'answer', 'question' => 'Which countries do you ship to?'])
            ->assertNotified('Request sent');

        $request = ClientRequest::sole();
        $this->assertSame([], $request->platforms);
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
        $this->assertSame($request->id, ClientMessage::sole()->client_request_id);

        $this->actingAs($this->owner);
        $this->assertSame('1', Messages::getNavigationBadge());
        Livewire::test(ClientAppStatus::class)->assertSee('YottoCode needs from you')->assertSee('Which countries do you ship to?');
        $this->get(Setup::getUrl())->assertOk()->assertSee('Which countries do you ship to?');

        Livewire::test(Messages::class)
            ->callAction(TestAction::make('answerRequest')->arguments(['request' => $request->id]), ['answer' => ''])
            ->assertHasFormErrors(['answer' => 'required']);

        Livewire::test(Messages::class)
            ->callAction(TestAction::make('answerRequest')->arguments(['request' => $request->id]), ['answer' => 'UAE and Saudi Arabia.'])
            ->assertNotified('Answer sent');

        $request->refresh();
        $this->assertSame(ClientRequest::ANSWERED, $request->status);
        $this->assertSame($this->owner->id, $request->closed_by);
        $this->assertSame($request->id, ClientMessage::latest('id')->first()->client_request_id);
        Notification::assertSentTo($this->staff, DatabaseNotification::class, fn (DatabaseNotification $notification): bool => $notification->data['title'] === 'Acme answered a request');
        Notification::assertSentTo($this->staff, StaffEmail::class, fn (StaffEmail $mail): bool => $mail->subject === 'Request answered: Acme');
        Livewire::test(ClientAppStatus::class)->assertDontSee('YottoCode needs from you');
    }

    public function test_an_open_request_puts_the_platforms_on_their_way_at_needs_your_action_and_answering_moves_them_back(): void
    {
        Queue::fake();
        $changer = app(AppStatusChanger::class);
        $changer->change($this->tenant, AppStatus::Building, platforms: [AppPlatform::Ios]);
        $changer->change($this->tenant->fresh(), AppStatus::TestReady, platforms: [AppPlatform::Android], testLink: 'https://play.google.com/apps/internaltest/1');

        $first = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_FILE, 'Upload a 1024 px icon.');

        $this->assertSame(AppStatus::NeedsAction, $this->platform(AppPlatform::Ios));
        $this->assertSame(AppStatus::NeedsAction, $this->platform(AppPlatform::Android));
        $this->assertSame('Upload a 1024 px icon.', $this->tenant->fresh()->app_status_reason);
        $this->assertSame(['status' => 'building', 'reason' => null, 'test_link' => null], $first->previous['ios']);

        // A second request while the first is open: the platforms stay with the first one.
        $second = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'What is your support phone number?');
        $this->assertSame([], $second->previous);
        $this->assertSame(['ios', 'android'], $second->platforms);

        // A file request needs a file.
        try {
            $this->requests()->answer($first, $this->owner, 'Here you go');
            $this->fail('Answered a file request without a file.');
        } catch (InvalidArgumentException) {
        }

        $this->requests()->answer($first, $this->owner, null, [self::png()]);

        // Still one open request: the platforms wait on it now, with its question.
        $this->assertSame(AppStatus::NeedsAction, $this->platform(AppPlatform::Ios));
        $this->assertSame('What is your support phone number?', $this->tenant->fresh()->app_status_reason);

        $this->requests()->answer($second->fresh(), $this->owner, '+971 4 000 0000');

        $this->assertSame(AppStatus::Building, $this->platform(AppPlatform::Ios));
        $this->assertSame(AppStatus::TestReady, $this->platform(AppPlatform::Android));
        $this->assertSame('https://play.google.com/apps/internaltest/1', $this->tenant->fresh()->platforms()['android']->test_link);
        $this->assertSame(AppStatus::Building, $this->tenant->fresh()->appStatus());
    }

    public function test_staff_close_a_request_and_a_platform_they_moved_meanwhile_stays_put(): void
    {
        Queue::fake();
        $changer = app(AppStatusChanger::class);
        $changer->change($this->tenant, AppStatus::Building);

        $request = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Confirm your app name.');
        $this->moveToStore($this->tenant->fresh(), AppStatus::Live, [AppPlatform::Ios]);

        $this->staffPage()
            ->callAction(TestAction::make('cancelRequest')->arguments(['request' => $request->id]))
            ->assertNotified('Request closed');

        $this->assertSame(ClientRequest::CANCELLED, $request->fresh()->status);
        $this->assertSame(AppStatus::Live, $this->platform(AppPlatform::Ios), 'staff moved it meanwhile');
        $this->assertSame(AppStatus::Building, $this->platform(AppPlatform::Android));

        // Closed is closed: answering it now is refused.
        $this->expectException(InvalidArgumentException::class);
        $this->requests()->answer($request->fresh(), $this->owner, 'Acme');
    }

    public function test_only_staff_ask_and_close_and_only_the_client_answers(): void
    {
        Queue::fake();

        try {
            $this->requests()->open($this->tenant, $this->owner, ClientRequest::KIND_ANSWER, 'Self-service?');
            $this->fail('A client opened a request.');
        } catch (InvalidArgumentException) {
        }

        $request = $this->requests()->open($this->tenant, $this->staff, ClientRequest::KIND_ANSWER, 'Your VAT number?');

        foreach ([fn () => $this->requests()->answer($request, $this->staff, 'Staff answering'), fn () => $this->requests()->cancel($request, $this->owner)] as $attempt) {
            try {
                $attempt();
                $this->fail('Refused action went through.');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertTrue($request->fresh()->isOpen());

        // Another client's owner can't answer it, nor see it.
        $other = $this->makeClient();
        try {
            $this->requests()->answer($request, $other, 'Not mine');
            $this->fail('Another client answered.');
        } catch (InvalidArgumentException) {
        }

        $this->actingAs($other);
        Livewire::test(Messages::class)->assertDontSee('Your VAT number?')
            ->callAction(TestAction::make('answerRequest')->arguments(['request' => $request->id]), ['answer' => 'x'])
            ->assertNotified('Already answered');
        $this->assertTrue($request->fresh()->isOpen());
    }

    public function test_a_message_counts_as_last_activity_on_the_staff_apps_page(): void
    {
        Queue::fake();
        $this->travelTo(now()->addDays(3));
        $message = $this->thread()->post($this->tenant, $this->owner, 'Any news?');

        $record = AppsBoard::query()->whereKey($this->tenant->id)->sole();

        $this->assertTrue(AppsBoard::lastActivity($record)->equalTo($message->created_at));
    }

    // ---- QA follow-ups ----

    public function test_closing_a_request_leaves_a_platform_staff_moved_meanwhile_and_hands_the_rest_on(): void
    {
        Queue::fake();
        $changer = app(AppStatusChanger::class);
        $changer->change($this->tenant, AppStatus::Building);

        $a = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question A');
        $b = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question B');
        $changer->change($this->tenant->fresh(), AppStatus::Reviewing, platforms: [AppPlatform::Ios]);

        $this->requests()->cancel($a->fresh(), $this->staff);

        $this->assertSame(AppStatus::Reviewing, $this->platform(AppPlatform::Ios), 'staff moved it: not handed to B');
        $this->assertSame(AppStatus::NeedsAction, $this->platform(AppPlatform::Android));
        $this->assertSame('Question B', $this->tenant->fresh()->platforms()['android']->reason);
        $this->assertArrayNotHasKey('ios', $b->fresh()->previous);

        $this->requests()->cancel($b->fresh(), $this->staff);
        $this->assertSame(AppStatus::Building, $this->platform(AppPlatform::Android));
        $this->assertSame(AppStatus::Reviewing, $this->platform(AppPlatform::Ios));
    }

    public function test_a_new_request_takes_a_platform_another_request_no_longer_holds(): void
    {
        Queue::fake();
        $changer = app(AppStatusChanger::class);
        $changer->change($this->tenant, AppStatus::Building);

        $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question A');
        $changer->change($this->tenant->fresh(), AppStatus::Reviewing, platforms: [AppPlatform::Ios]);

        $b = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question B');

        $this->assertSame(['ios'], array_keys($b->previous), 'Android is still held by A');
        $this->assertSame('reviewing', $b->previous['ios']['status']);
        $this->assertSame('Question B', $this->tenant->fresh()->platforms()['ios']->reason);
        $this->assertSame('Question A', $this->tenant->fresh()->platforms()['android']->reason);
    }

    public function test_a_store_reset_with_open_requests_stays_reset(): void
    {
        Queue::fake();
        app(AppStatusChanger::class)->change($this->tenant, AppStatus::Building);
        $a = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question A');
        $b = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question B');

        app(AppStatusChanger::class)->restart($this->tenant->fresh());
        $this->requests()->cancel($a->fresh(), $this->staff);
        $this->requests()->answer($b->fresh(), $this->owner, 'Done');

        foreach (AppPlatform::cases() as $platform) {
            $this->assertSame(AppStatus::SettingUp, $this->platform($platform));
        }
    }

    public function test_the_thanks_note_is_in_the_clients_language(): void
    {
        Queue::fake();
        $this->tenant->update(['languages' => [['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'ar']);
        app(AppStatusChanger::class)->change($this->tenant, AppStatus::Building);
        $request = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question');

        $this->requests()->answer($request, $this->owner, 'Answer');

        $this->assertSame('شكرًا على إجابتك.', AppStatusEvent::latest('id')->first()->note);
    }

    public function test_client_words_are_escaped_in_the_staff_bell(): void
    {
        Queue::fake();
        Notification::fake();
        $this->tenant->update(['name' => 'Acme <img src=x onerror=alert(1)>']);
        $this->owner->update(['name' => '<b>Owner</b>']);

        $this->thread()->post($this->tenant->fresh(), $this->owner->fresh(), '<a href="https://evil.test">Click</a>');
        $request = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Question');
        $this->requests()->answer($request, $this->owner->fresh(), 'Answer');

        Notification::assertSentTo($this->staff, DatabaseNotification::class, function (DatabaseNotification $notification): bool {
            $text = $notification->data['title'].' '.$notification->data['body'];

            return ! str_contains($text, '<img') && ! str_contains($text, '<a ') && ! str_contains($text, '<b>');
        });
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 2);
    }

    public function test_files_and_the_email_slot_go_when_the_message_is_rolled_back(): void
    {
        Queue::fake();

        try {
            DB::transaction(function (): void {
                $this->thread()->post($this->tenant, $this->owner, 'Logo', [self::png()]);
                throw new \RuntimeException('Something later failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, ClientMessage::count());
        $this->assertSame([], Storage::disk(MessageAttachments::DISK)->allFiles());
        Queue::assertNotPushed(SendMessageDigest::class);
        $this->assertFalse(Cache::has(SendMessageDigest::pendingKey($this->tenant->id, ClientThread::STAFF)));
    }

    public function test_a_deleted_clients_message_files_are_deleted(): void
    {
        Queue::fake();
        $this->thread()->post($this->tenant, $this->owner, 'Logo', [self::png()]);
        $path = ClientMessageAttachment::sole()->path;
        Storage::disk(MessageAttachments::DISK)->assertExists($path);

        $this->tenant->delete();

        Storage::disk(MessageAttachments::DISK)->assertMissing($path);
    }

    public function test_two_requests_with_the_same_question_are_never_confused(): void
    {
        Queue::fake();
        $changer = app(AppStatusChanger::class);
        $changer->change($this->tenant, AppStatus::Building);

        $a = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Same question?');
        $changer->change($this->tenant->fresh(), AppStatus::Reviewing, platforms: [AppPlatform::Ios]);
        $b = $this->requests()->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Same question?');

        $this->assertSame(['ios'], array_keys($b->previous));
        $this->assertSame($b->id, $this->tenant->fresh()->platforms()['ios']->held_by_request_id);
        $this->assertSame($a->id, $this->tenant->fresh()->platforms()['android']->held_by_request_id);

        // Closing A must not move iOS, which B holds; Android goes to B.
        $this->requests()->cancel($a->fresh(), $this->staff);
        $this->assertSame(AppStatus::NeedsAction, $this->platform(AppPlatform::Ios));
        $this->assertSame(AppStatus::NeedsAction, $this->platform(AppPlatform::Android));
        $this->assertSame($b->id, $this->tenant->fresh()->platforms()['android']->held_by_request_id);

        $this->requests()->cancel($b->fresh(), $this->staff);
        $this->assertSame(AppStatus::Reviewing, $this->platform(AppPlatform::Ios));
        $this->assertSame(AppStatus::Building, $this->platform(AppPlatform::Android));
        $this->assertNull($this->tenant->fresh()->platforms()['ios']->held_by_request_id);
    }

    public function test_a_failed_attachment_row_leaves_no_file(): void
    {
        Queue::fake();
        ClientMessageAttachment::creating(fn () => throw new \RuntimeException('Database is down'));

        try {
            $this->thread()->post($this->tenant, $this->owner, 'Logo', [self::png()]);
            $this->fail('The post went through.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Database is down', $e->getMessage());
        }

        $this->assertSame([], Storage::disk(MessageAttachments::DISK)->allFiles());
        $this->assertSame(0, ClientMessage::count());
    }
}
