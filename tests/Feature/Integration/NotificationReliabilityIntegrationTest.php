<?php

namespace Tests\Feature\Integration;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Enums\QueueName;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Integration\InteractsWithRabbitMq;
use Tests\TestCase;

class NotificationReliabilityIntegrationTest extends TestCase
{
    use InteractsWithRabbitMq;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->integrationServicesAvailable()) {
            $this->markTestSkipped('Integration services (PostgreSQL, RabbitMQ) are not available.');
        }

        $this->setUpRabbitMqTopology();
    }

    public function test_critical_queue_is_processed_while_marketing_remains_queued(): void
    {
        config(['notifications.mock.sms_immediate_delivery' => true]);

        $marketingSubscriberIds = collect(range(1, 5))
            ->map(fn (int $i) => '+7900123450'.$i)
            ->all();

        $criticalSubscriberId = '+79009999999';

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Marketing->value,
            'message' => 'Marketing backlog',
            'subscriber_ids' => $marketingSubscriberIds,
        ])->assertAccepted();

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => 'Urgent OTP',
            'subscriber_ids' => [$criticalSubscriberId],
        ])->assertAccepted();

        $this->consumeOneJob(QueueName::Critical->value);

        $critical = Notification::query()
            ->where('subscriber_id', $criticalSubscriberId)
            ->first();

        $this->assertNotNull($critical);
        $this->assertSame(NotificationStatus::Delivered, $critical->status);

        $this->assertSame(
            5,
            Notification::query()
                ->whereIn('subscriber_id', $marketingSubscriberIds)
                ->where('status', NotificationStatus::Queued)
                ->count(),
        );

        $this->consumeOneJob(QueueName::Marketing->value);

        $this->assertSame(
            1,
            Notification::query()
                ->whereIn('subscriber_id', $marketingSubscriberIds)
                ->where('status', NotificationStatus::Delivered)
                ->count(),
        );
    }

    public function test_transient_failure_retries_through_rabbitmq_then_succeeds(): void
    {
        config(['notifications.mock.sms_immediate_delivery' => true]);

        $subscriberId = '+79001234567';
        $message = 'Retry [TRANSIENT_FAIL_ONCE] code';

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => $message,
            'subscriber_ids' => [$subscriberId],
        ])->assertAccepted();

        $this->consumeOneJob(QueueName::Critical->value);

        $notification = Notification::query()
            ->where('subscriber_id', $subscriberId)
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame(NotificationStatus::Queued, $notification->status);
        $this->assertSame(1, $notification->attempts);
        $this->assertNotNull($notification->last_error);

        $this->consumeOneJob(QueueName::Critical->value);

        $notification->refresh();

        $this->assertSame(NotificationStatus::Delivered, $notification->status);
        $this->assertSame(2, $notification->attempts);
        $this->assertNull($notification->last_error);
    }

    public function test_permanent_failure_marks_notification_rejected_via_consumer(): void
    {
        $subscriberId = '+79007654321';

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => 'Invalid [PERMANENT_FAIL] number',
            'subscriber_ids' => [$subscriberId],
        ])->assertAccepted();

        $this->consumeOneJob(QueueName::Critical->value);

        $notification = Notification::query()
            ->where('subscriber_id', $subscriberId)
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame(NotificationStatus::Rejected, $notification->status);
        $this->assertSame(1, $notification->attempts);
        $this->assertNotNull($notification->rejected_at);
        $this->assertStringContainsString('rejected', strtolower((string) $notification->last_error));
    }

    public function test_email_webhook_reject_marks_notification_rejected_end_to_end(): void
    {
        $subscriberId = 'bounce@example.com';

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Email->value,
            'priority' => NotificationPriority::Marketing->value,
            'message' => 'Bounce [WEBHOOK_REJECT]',
            'subscriber_ids' => [$subscriberId],
        ])->assertAccepted();

        $this->consumeOneJob(QueueName::Marketing->value);

        $notification = Notification::query()
            ->where('subscriber_id', $subscriberId)
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame(NotificationStatus::Sent, $notification->status);

        $this->postJson('/api/v1/webhooks/provider', [
            'provider_message_id' => $notification->provider_message_id,
            'status' => 'rejected',
            'error' => 'Mailbox does not exist',
        ])->assertOk();

        $notification->refresh();

        $this->assertSame(NotificationStatus::Rejected, $notification->status);
        $this->assertSame('Mailbox does not exist', $notification->last_error);
    }

    public function test_idempotency_does_not_enqueue_duplicate_rabbitmq_jobs(): void
    {
        config(['notifications.mock.sms_immediate_delivery' => true]);

        $subscriberId = '+79001111111';
        $payload = [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => 'Idempotent RabbitMQ',
            'subscriber_ids' => [$subscriberId],
        ];
        $idempotencyKey = 'integration-rabbitmq-'.Str::uuid()->toString();

        $this->postJson('/api/v1/notifications/bulk', $payload, [
            'Idempotency-Key' => $idempotencyKey,
        ])->assertAccepted();

        $this->postJson('/api/v1/notifications/bulk', $payload, [
            'Idempotency-Key' => $idempotencyKey,
        ])->assertOk();

        $this->assertDatabaseCount('notification_batches', 1);
        $this->assertDatabaseCount('notifications', 1);

        $this->consumeOneJob(QueueName::Critical->value);

        $notification = Notification::query()
            ->where('subscriber_id', $subscriberId)
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame(NotificationStatus::Delivered, $notification->status);
        $this->assertSame(1, Notification::query()->count());
    }

    private function integrationServicesAvailable(): bool
    {
        return env('RUN_INTEGRATION_TESTS', false) === true
            || env('RUN_INTEGRATION_TESTS', false) === 'true';
    }
}
