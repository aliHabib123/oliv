<?php

namespace Tests\Feature\Push;

use App\Jobs\SendPushBatch;
use App\Models\DeviceToken;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Push\PushAudience;
use App\Services\Push\PushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\Support\FakesFirebase;
use Tests\TestCase;

/**
 * Card 3.20 QA: a queued batch finishes well before the queue would hand it to another worker,
 * and a send's final status is always worked out again from its counted audience and the
 * devices FCM accepted, so an early or repeated finish can't leave a wrong status behind.
 */
class PushSendCompletionTest extends TestCase
{
    use FakesFirebase;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeFirebase();
        $this->tenant = $this->withFirebase(Tenant::create(['name' => 'Acme', 'status' => 'active']));
    }

    private function devices(int $count): void
    {
        DeviceToken::insert(array_map(fn (int $i) => [
            'tenant_id' => $this->tenant->id, 'push_token' => "device-{$i}", 'provider' => 'firebase', 'created_at' => now(), 'updated_at' => now(),
        ], range(1, $count)));
    }

    private function sendingPush(int $devices): PushSend
    {
        return PushSend::create([
            'tenant_id' => $this->tenant->id, 'target' => PushAudience::ALL_DEVICES, 'title' => 'Sale', 'message' => 'Today',
            'customer_count' => 0, 'device_count' => $devices, 'recipients' => 0, 'failed_count' => 0, 'status' => PushSend::STATUS_SENDING,
        ]);
    }

    public function test_a_batch_job_always_ends_inside_the_queues_retry_window(): void
    {
        $job = new SendPushBatch(1, [], 'Sale', 'Today');
        $worstCase = (int) ceil(PushSender::BATCH_SIZE / FirebaseMessaging::CONCURRENCY) * FirebaseMessaging::HTTP_TIMEOUT + FirebaseMessaging::HTTP_TIMEOUT;

        $this->assertLessThanOrEqual($job->timeout, $worstCase);
        $this->assertLessThanOrEqual(config('queue.connections.database.retry_after') - 10, $job->timeout);
        $this->assertSame(1, $job->tries);
        $this->assertTrue($job->failOnTimeout);
    }

    public function test_an_early_finish_is_corrected_by_a_batch_that_ends_later(): void
    {
        $send = $this->sendingPush(10);
        $sender = app(PushSender::class);

        $sender->deliver($send, ['a', 'b', 'c', 'd'], 'Sale', 'Today');
        PushSender::finish($send->id);

        $send->refresh();
        $this->assertSame([PushSend::STATUS_PARTIAL, 10, 4, 6], [$send->status, $send->device_count, $send->recipients, $send->failed_count]);
        $this->assertSame('6 device(s) were not reached: removed since the send started, or their batch did not finish.', $send->error);

        // The batch that was still sending reports in after the finish.
        $sender->deliver($send, ['e', 'f', 'g', 'h', 'i', 'j'], 'Sale', 'Today');

        $send->refresh();
        $this->assertSame([PushSend::STATUS_SENT, 10, 10, 0, null], [$send->status, $send->device_count, $send->recipients, $send->failed_count, $send->error]);

        PushSender::finish($send->id);
        $this->assertSame([PushSend::STATUS_SENT, 10, 0], [$send->refresh()->status, $send->recipients, $send->failed_count], 'Finishing again changes nothing.');
    }

    public function test_devices_of_a_batch_that_never_ran_count_as_failed_and_the_audience_is_kept(): void
    {
        $send = $this->sendingPush(PushSender::BATCH_SIZE * 2);

        app(PushSender::class)->deliver($send, array_map(fn (int $i) => "device-{$i}", range(1, PushSender::BATCH_SIZE)), 'Sale', 'Today');
        PushSender::finish($send->id);

        $send->refresh();
        $this->assertSame([PushSend::STATUS_PARTIAL, PushSender::BATCH_SIZE * 2, PushSender::BATCH_SIZE, PushSender::BATCH_SIZE], [
            $send->status, $send->device_count, $send->recipients, $send->failed_count,
        ]);
    }

    public function test_an_unexpected_error_while_sending_inline_still_finishes_the_send(): void
    {
        $this->devices(3);
        $firebase = Mockery::mock(FirebaseMessaging::class)->makePartial();
        $firebase->shouldReceive('send')->andThrow(new RuntimeException('database went away'));
        $this->app->instance(FirebaseMessaging::class, $firebase);

        $send = app(PushSender::class)->send($this->tenant, null, PushAudience::ALL_DEVICES, [], 'Sale', 'Today');

        $this->assertSame([PushSend::STATUS_FAILED, 3, 0, 3], [$send->status, $send->device_count, $send->recipients, $send->failed_count]);
        $this->assertSame('Sending stopped on an unexpected error.', $send->error);
    }

    public function test_queued_batches_share_one_access_token(): void
    {
        $this->devices(PushSender::BATCH_SIZE * 2 + 1);

        $send = app(PushSender::class)->send($this->tenant, null, PushAudience::ALL_DEVICES, [], 'Sale', 'Today');

        $this->assertSame(3, DB::table('job_batches')->value('total_jobs'));
        $this->assertSame(1, $this->oauthCalls);
        $this->assertSame([PushSend::STATUS_SENT, PushSender::BATCH_SIZE * 2 + 1], [$send->status, $send->recipients]);
    }

    public function test_a_refused_key_stops_a_large_send_before_any_batch_is_queued(): void
    {
        Bus::fake();
        $this->devices(PushSender::INLINE_LIMIT + 1);
        $this->oauthRespond = fn () => Http::response(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 400);

        $send = app(PushSender::class)->send($this->tenant, null, PushAudience::ALL_DEVICES, [], 'Sale', 'Today');

        Bus::assertNothingBatched();
        $this->assertSame([PushSend::STATUS_FAILED, PushSender::INLINE_LIMIT + 1, 'Google refused the Firebase server key: Invalid JWT Signature.'], [
            $send->status, $send->failed_count, $send->error,
        ]);
    }
}
