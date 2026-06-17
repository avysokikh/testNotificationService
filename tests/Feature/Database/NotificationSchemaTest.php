<?php

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationBatch;
use App\Models\NotificationStatusHistory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('notification tables exist', function () {
    expect(Schema::hasTable('notification_batches'))->toBeTrue();
    expect(Schema::hasTable('notifications'))->toBeTrue();
    expect(Schema::hasTable('notification_status_history'))->toBeTrue();

    expect(Schema::hasColumns('notification_batches', [
        'id', 'channel', 'priority', 'message', 'idempotency_key', 'total_count', 'created_at', 'updated_at',
    ]))->toBeTrue();

    expect(Schema::hasColumns('notifications', [
        'id', 'batch_id', 'subscriber_id', 'channel', 'priority', 'status',
        'provider_message_id', 'attempts', 'last_error',
        'sent_at', 'delivered_at', 'rejected_at', 'created_at', 'updated_at',
    ]))->toBeTrue();

    expect(Schema::hasColumns('notification_status_history', [
        'id', 'notification_id', 'from_status', 'to_status', 'meta', 'created_at',
    ]))->toBeTrue();
});

test('can persist batch with notifications and status history', function () {
    $batch = NotificationBatch::factory()->critical()->create([
        'channel' => NotificationChannel::Email,
        'message' => 'Your code: 1234',
        'total_count' => 2,
    ]);

    $first = Notification::factory()->forBatch($batch)->create([
        'subscriber_id' => 'alice@example.com',
        'status' => NotificationStatus::Queued,
    ]);

    $second = Notification::factory()->forBatch($batch)->create([
        'subscriber_id' => 'bob@example.com',
        'status' => NotificationStatus::Sent,
        'provider_message_id' => 'provider-1',
        'sent_at' => now(),
    ]);

    NotificationStatusHistory::factory()->create([
        'notification_id' => $second->id,
        'from_status' => NotificationStatus::Queued,
        'to_status' => NotificationStatus::Sent,
        'meta' => ['provider' => 'mock'],
    ]);

    $this->assertDatabaseCount('notification_batches', 1);
    $this->assertDatabaseCount('notifications', 2);
    $this->assertDatabaseCount('notification_status_history', 1);

    $batch->refresh()->load('notifications.statusHistory');

    expect($batch->channel)->toBe(NotificationChannel::Email);
    expect($batch->priority)->toBe(NotificationPriority::Critical);
    expect($batch->notifications)->toHaveCount(2);
    expect($second->fresh()->status)->toBe(NotificationStatus::Sent);
    expect($second->provider_message_id)->toBe('provider-1');
    expect($second->fresh()->statusHistory)->toHaveCount(1);
});

test('idempotency key must be unique per batch', function () {
    NotificationBatch::factory()->withIdempotencyKey('duplicate-key')->create();

    expect(fn () => NotificationBatch::factory()->withIdempotencyKey('duplicate-key')->create())
        ->toThrow(QueryException::class);
});

test('subscriber must be unique within batch', function () {
    $batch = NotificationBatch::factory()->create();
    $subscriberId = '+79001234567';

    Notification::factory()->forBatch($batch)->create([
        'subscriber_id' => $subscriberId,
    ]);

    expect(fn () => Notification::factory()->forBatch($batch)->create([
        'subscriber_id' => $subscriberId,
    ]))->toThrow(QueryException::class);
});

test('same subscriber can exist in different batches', function () {
    $subscriberId = '+79001234567';

    Notification::factory()->create(['subscriber_id' => $subscriberId]);
    Notification::factory()->create(['subscriber_id' => $subscriberId]);

    $this->assertDatabaseCount('notifications', 2);
});

test('deleting batch cascades to notifications and history', function () {
    $batch = NotificationBatch::factory()->create();
    $notification = Notification::factory()->forBatch($batch)->create();

    NotificationStatusHistory::factory()->create([
        'notification_id' => $notification->id,
        'to_status' => NotificationStatus::Queued,
    ]);

    $batch->delete();

    $this->assertDatabaseCount('notifications', 0);
    $this->assertDatabaseCount('notification_status_history', 0);
});

test('subscriber notifications can be queried by subscriber id', function () {
    $subscriberId = '+79001234567';

    Notification::factory()->count(3)->create([
        'subscriber_id' => $subscriberId,
    ]);

    Notification::factory()->count(2)->create();

    $results = Notification::query()
        ->where('subscriber_id', $subscriberId)
        ->orderByDesc('created_at')
        ->get();

    expect($results)->toHaveCount(3);
    expect($results->every(fn (Notification $n) => $n->subscriber_id === $subscriberId))->toBeTrue();
});
