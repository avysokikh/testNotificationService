<?php

namespace Tests\Feature\Jobs;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Exceptions\Notification\TransientProviderException;
use App\Jobs\SendNotificationJob;
use App\Jobs\SimulateProviderWebhookJob;
use App\Models\Notification;
use App\Models\NotificationBatch;
use App\Services\Notification\NotificationSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SendNotificationJobTest extends TestCase
{
    use RefreshDatabase;

    private function createQueuedNotification(
        NotificationChannel $channel = NotificationChannel::Sms,
        string $message = 'Your code: 1234',
    ): Notification {
        $batch = NotificationBatch::factory()->create([
            'channel' => $channel,
            'priority' => NotificationPriority::Critical,
            'message' => $message,
            'total_count' => 1,
        ]);

        return Notification::factory()->forBatch($batch)->create([
            'status' => NotificationStatus::Queued,
        ]);
    }

    private function runJob(Notification $notification): void
    {
        SendNotificationJob::dispatchSync($notification->id);
    }

    public function test_job_sends_email_and_stays_sent_until_webhook(): void
    {
        Queue::fake([SimulateProviderWebhookJob::class]);

        $notification = $this->createQueuedNotification(NotificationChannel::Email, 'Welcome aboard');

        $this->runJob($notification);

        $notification->refresh();

        $this->assertSame(NotificationStatus::Sent, $notification->status);
        $this->assertStringStartsWith('email-', $notification->provider_message_id);
        $this->assertNotNull($notification->sent_at);
        $this->assertNull($notification->delivered_at);
    }

    public function test_job_skips_missing_notification(): void
    {
        (new SendNotificationJob(Str::uuid()->toString()))->handle(app(NotificationSender::class));

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_job_skips_already_processed_notifications(): void
    {
        $notification = Notification::factory()->sent()->create();

        $this->runJob($notification);

        $notification->refresh();

        $this->assertSame(NotificationStatus::Sent, $notification->status);
        $this->assertSame(0, $notification->attempts);
    }

    public function test_job_marks_permanent_provider_failure_as_rejected(): void
    {
        $notification = $this->createQueuedNotification(message: 'Invalid [PERMANENT_FAIL] payload');

        $this->runJob($notification);

        $notification->refresh();

        $this->assertSame(NotificationStatus::Rejected, $notification->status);
        $this->assertSame(1, $notification->attempts);
        $this->assertNotNull($notification->rejected_at);
        $this->assertStringContainsString('rejected', strtolower((string) $notification->last_error));
    }

    public function test_job_records_transient_failure_and_rethrows_for_retry(): void
    {
        $notification = $this->createQueuedNotification(message: 'Retry [TRANSIENT_FAIL] later');

        try {
            (new SendNotificationJob($notification->id))->handle(app(NotificationSender::class));
            $this->fail('Expected TransientProviderException was not thrown.');
        } catch (TransientProviderException) {
            // expected
        }

        $notification->refresh();

        $this->assertSame(NotificationStatus::Queued, $notification->status);
        $this->assertSame(1, $notification->attempts);
        $this->assertNotNull($notification->last_error);
    }

    public function test_job_succeeds_on_second_attempt_after_transient_fail_once(): void
    {
        config(['notifications.mock.sms_immediate_delivery' => true]);

        $notification = $this->createQueuedNotification(message: 'Code [TRANSIENT_FAIL_ONCE]');
        $sender = app(NotificationSender::class);
        $job = new SendNotificationJob($notification->id);

        try {
            $job->handle($sender);
            $this->fail('Expected TransientProviderException was not thrown.');
        } catch (TransientProviderException) {
            // expected
        }

        $job->handle($sender);

        $notification->refresh();

        $this->assertSame(NotificationStatus::Delivered, $notification->status);
        $this->assertSame(2, $notification->attempts);
    }

    public function test_job_sends_sms_and_marks_delivered_when_immediate_delivery_enabled(): void
    {
        config(['notifications.mock.sms_immediate_delivery' => true]);

        $notification = $this->createQueuedNotification();

        $this->runJob($notification);

        $fresh = $notification->fresh();

        $this->assertSame(NotificationStatus::Delivered, $fresh->status);
        $this->assertStringStartsWith('sms-', (string) $fresh->provider_message_id);
        $this->assertNotNull($fresh->delivered_at);
    }

    public function test_failed_marks_notification_rejected_after_retries_exhausted(): void
    {
        $notification = $this->createQueuedNotification(message: 'Retry [TRANSIENT_FAIL] later');

        (new SendNotificationJob($notification->id))->failed(
            new TransientProviderException('SMS provider is temporarily unavailable.'),
        );

        $notification->refresh();

        $this->assertSame(NotificationStatus::Rejected, $notification->status);
        $this->assertNotNull($notification->rejected_at);
        $this->assertStringContainsString('temporarily unavailable', (string) $notification->last_error);
    }
}
