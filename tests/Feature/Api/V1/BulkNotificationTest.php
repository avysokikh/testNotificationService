<?php

namespace Tests\Feature\Api\V1;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Enums\QueueName;
use App\Jobs\SendNotificationJob;
use App\Models\Notification;
use App\Models\NotificationBatch;
use App\Models\NotificationStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class BulkNotificationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        $channel = $overrides['channel'] ?? NotificationChannel::Sms->value;

        $defaultRecipients = $channel === NotificationChannel::Email->value
            ? ['alice@example.com', 'bob@example.com']
            : ['+79001234567', '+79007654321'];

        return array_merge([
            'channel' => NotificationChannel::Sms->value,
            'priority' => NotificationPriority::Critical->value,
            'message' => 'Your code: 1234',
            'subscriber_ids' => $defaultRecipients,
        ], $overrides);
    }

    public function test_bulk_notification_queues_notifications_and_dispatches_jobs(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/v1/notifications/bulk', $this->validPayload());

        $response->assertAccepted()
            ->assertJsonPath('data.channel', 'sms')
            ->assertJsonPath('data.priority', 'critical')
            ->assertJsonPath('data.total_count', 2)
            ->assertJsonPath('data.status', 'queued');

        $batchId = $response->json('data.batch_id');

        $this->assertDatabaseHas('notification_batches', [
            'id' => $batchId,
            'total_count' => 2,
        ]);

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('notification_status_history', 2);

        $this->assertSame(2, Notification::query()->where('status', NotificationStatus::Queued)->count());

        Queue::assertPushed(SendNotificationJob::class, 2);
        Queue::assertPushed(SendNotificationJob::class, function (SendNotificationJob $job) {
            return $job->queue === QueueName::Critical->value;
        });
    }

    public function test_bulk_notification_dispatches_marketing_jobs_to_marketing_queue(): void
    {
        Queue::fake();

        $this->postJson('/api/v1/notifications/bulk', $this->validPayload([
            'priority' => NotificationPriority::Marketing->value,
        ]))->assertAccepted();

        Queue::assertPushed(SendNotificationJob::class, function (SendNotificationJob $job) {
            return $job->queue === QueueName::Marketing->value;
        });
    }

    public function test_bulk_notification_validates_request(): void
    {
        $response = $this->postJson('/api/v1/notifications/bulk', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['channel', 'priority', 'message', 'subscriber_ids']);
    }

    public function test_bulk_notification_rejects_duplicate_subscriber_ids(): void
    {
        $phone = '+79001234567';

        $response = $this->postJson('/api/v1/notifications/bulk', $this->validPayload([
            'subscriber_ids' => [$phone, $phone],
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['subscriber_ids.1']);
    }

    public function test_bulk_notification_rejects_invalid_phone_for_sms_channel(): void
    {
        $response = $this->postJson('/api/v1/notifications/bulk', $this->validPayload([
            'subscriber_ids' => ['not-a-phone', '+79001234567'],
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['subscriber_ids.0']);
    }

    public function test_bulk_notification_rejects_email_for_sms_channel(): void
    {
        $response = $this->postJson('/api/v1/notifications/bulk', $this->validPayload([
            'subscriber_ids' => ['user@example.com'],
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['subscriber_ids.0']);
    }

    public function test_bulk_notification_rejects_invalid_email_for_email_channel(): void
    {
        $response = $this->postJson('/api/v1/notifications/bulk', $this->validPayload([
            'channel' => NotificationChannel::Email->value,
            'subscriber_ids' => ['not-an-email', 'alice@example.com'],
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['subscriber_ids.0']);
    }

    public function test_bulk_notification_rejects_phone_for_email_channel(): void
    {
        $response = $this->postJson('/api/v1/notifications/bulk', $this->validPayload([
            'channel' => NotificationChannel::Email->value,
            'subscriber_ids' => ['+79001234567'],
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['subscriber_ids.0']);
    }

    public function test_bulk_notification_is_idempotent_with_header(): void
    {
        Queue::fake();

        $payload = $this->validPayload();
        $idempotencyKey = 'bulk-'.Str::uuid()->toString();

        $first = $this->postJson('/api/v1/notifications/bulk', $payload, [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $first->assertAccepted();
        $batchId = $first->json('data.batch_id');

        $second = $this->postJson('/api/v1/notifications/bulk', $payload, [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $second->assertOk()
            ->assertJsonPath('data.batch_id', $batchId);

        $this->assertDatabaseCount('notification_batches', 1);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('notification_status_history', 2);

        Queue::assertPushed(SendNotificationJob::class, 2);
    }

    public function test_bulk_notification_without_idempotency_header_always_creates_new_batch(): void
    {
        Queue::fake();

        $payload = $this->validPayload();

        $this->postJson('/api/v1/notifications/bulk', $payload)->assertAccepted();
        $this->postJson('/api/v1/notifications/bulk', $payload)->assertAccepted();

        $this->assertDatabaseCount('notification_batches', 2);
        $this->assertDatabaseCount('notifications', 4);

        Queue::assertPushed(SendNotificationJob::class, 4);
    }

    public function test_bulk_notification_records_status_history_as_queued(): void
    {
        Queue::fake();

        $this->postJson('/api/v1/notifications/bulk', $this->validPayload([
            'subscriber_ids' => ['+79001234567'],
        ]))->assertAccepted();

        $history = NotificationStatusHistory::query()->first();

        $this->assertNotNull($history);
        $this->assertNull($history->from_status);
        $this->assertSame(NotificationStatus::Queued, $history->to_status);
    }
}
