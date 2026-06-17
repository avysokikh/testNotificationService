<?php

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

uses(RefreshDatabase::class);

/**
 * @return array<string, mixed>
 */
function validBulkPayload(array $overrides = []): array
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

test('bulk notification queues notifications and dispatches jobs', function () {
    Queue::fake();

    $response = $this->postJson('/api/v1/notifications/bulk', validBulkPayload());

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

    expect(Notification::query()->where('status', NotificationStatus::Queued)->count())->toBe(2);

    Queue::assertPushed(SendNotificationJob::class, 2);
    Queue::assertPushed(SendNotificationJob::class, function (SendNotificationJob $job) {
        return $job->queue === QueueName::Critical->value;
    });
});

test('bulk notification dispatches marketing jobs to marketing queue', function () {
    Queue::fake();

    $this->postJson('/api/v1/notifications/bulk', validBulkPayload([
        'priority' => NotificationPriority::Marketing->value,
    ]))->assertAccepted();

    Queue::assertPushed(SendNotificationJob::class, function (SendNotificationJob $job) {
        return $job->queue === QueueName::Marketing->value;
    });
});

test('bulk notification validates request', function () {
    $response = $this->postJson('/api/v1/notifications/bulk', []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['channel', 'priority', 'message', 'subscriber_ids']);
});

test('bulk notification rejects duplicate subscriber ids', function () {
    $phone = '+79001234567';

    $response = $this->postJson('/api/v1/notifications/bulk', validBulkPayload([
        'subscriber_ids' => [$phone, $phone],
    ]));

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['subscriber_ids.1']);
});

test('bulk notification rejects invalid phone for sms channel', function () {
    $response = $this->postJson('/api/v1/notifications/bulk', validBulkPayload([
        'subscriber_ids' => ['not-a-phone', '+79001234567'],
    ]));

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['subscriber_ids.0']);
});

test('bulk notification rejects email for sms channel', function () {
    $response = $this->postJson('/api/v1/notifications/bulk', validBulkPayload([
        'subscriber_ids' => ['user@example.com'],
    ]));

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['subscriber_ids.0']);
});

test('bulk notification rejects invalid email for email channel', function () {
    $response = $this->postJson('/api/v1/notifications/bulk', validBulkPayload([
        'channel' => NotificationChannel::Email->value,
        'subscriber_ids' => ['not-an-email', 'alice@example.com'],
    ]));

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['subscriber_ids.0']);
});

test('bulk notification rejects phone for email channel', function () {
    $response = $this->postJson('/api/v1/notifications/bulk', validBulkPayload([
        'channel' => NotificationChannel::Email->value,
        'subscriber_ids' => ['+79001234567'],
    ]));

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['subscriber_ids.0']);
});

test('bulk notification is idempotent with header', function () {
    Queue::fake();

    $payload = validBulkPayload();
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
});

test('bulk notification without idempotency header always creates new batch', function () {
    Queue::fake();

    $payload = validBulkPayload();

    $this->postJson('/api/v1/notifications/bulk', $payload)->assertAccepted();
    $this->postJson('/api/v1/notifications/bulk', $payload)->assertAccepted();

    $this->assertDatabaseCount('notification_batches', 2);
    $this->assertDatabaseCount('notifications', 4);

    Queue::assertPushed(SendNotificationJob::class, 4);
});

test('bulk notification records status history as queued', function () {
    Queue::fake();

    $this->postJson('/api/v1/notifications/bulk', validBulkPayload([
        'subscriber_ids' => ['+79001234567'],
    ]))->assertAccepted();

    $history = NotificationStatusHistory::query()->first();

    expect($history)->not->toBeNull();
    expect($history->from_status)->toBeNull();
    expect($history->to_status)->toBe(NotificationStatus::Queued);
});
