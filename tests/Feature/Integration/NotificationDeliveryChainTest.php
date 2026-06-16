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

class NotificationDeliveryChainTest extends TestCase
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

    public function test_sms_bulk_delivery_reaches_delivered_via_consumer(): void
    {
        config(['notifications.mock.sms_immediate_delivery' => true]);

        $subscriberId = '+79001234567';

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => 'Your code: 4242',
            'subscriber_ids' => [$subscriberId],
        ])->assertAccepted();

        $this->consumeOneJob(QueueName::Critical->value);

        $notification = Notification::query()->where('subscriber_id', $subscriberId)->first();

        $this->assertNotNull($notification);
        $this->assertSame(NotificationStatus::Delivered, $notification->status);
        $this->assertNotNull($notification->provider_message_id);
    }

    public function test_email_bulk_reaches_sent_then_delivered_via_webhook(): void
    {
        $subscriberId = 'alice@example.com';

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Email->value,
            'priority' => NotificationPriority::Marketing->value,
            'message' => 'Monthly newsletter',
            'subscriber_ids' => [$subscriberId],
        ])->assertAccepted();

        $this->consumeOneJob(QueueName::Marketing->value);

        $notification = Notification::query()->where('subscriber_id', $subscriberId)->first();

        $this->assertNotNull($notification);
        $this->assertSame(NotificationStatus::Sent, $notification->status);

        $this->postJson('/api/v1/webhooks/provider', [
            'provider_message_id' => $notification->provider_message_id,
            'status' => 'delivered',
        ])->assertOk();

        $this->assertSame(NotificationStatus::Delivered, $notification->fresh()->status);
    }

    public function test_subscriber_history_returns_delivered_notification(): void
    {
        config(['notifications.mock.sms_immediate_delivery' => true]);

        $subscriberId = '+79001234567';

        $this->postJson('/api/v1/notifications/bulk', [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => 'History check',
            'subscriber_ids' => [$subscriberId],
        ])->assertAccepted();

        $this->consumeOneJob(QueueName::Critical->value);

        $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'delivered')
            ->assertJsonPath('data.0.message', 'History check');
    }

    public function test_bulk_idempotency_with_real_database(): void
    {
        $subscriberId = '+79008888888';
        $payload = [
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => 'Idempotent',
            'subscriber_ids' => [$subscriberId],
        ];
        $key = 'integration-'.Str::uuid()->toString();

        $first = $this->postJson('/api/v1/notifications/bulk', $payload, [
            'Idempotency-Key' => $key,
        ]);

        $first->assertAccepted();
        $batchId = $first->json('data.batch_id');

        $second = $this->postJson('/api/v1/notifications/bulk', $payload, [
            'Idempotency-Key' => $key,
        ]);

        $second->assertOk()
            ->assertJsonPath('data.batch_id', $batchId);

        $this->assertDatabaseCount('notification_batches', 1);
        $this->assertDatabaseCount('notifications', 1);
    }

    private function integrationServicesAvailable(): bool
    {
        return env('RUN_INTEGRATION_TESTS', false) === true
            || env('RUN_INTEGRATION_TESTS', false) === 'true';
    }
}
