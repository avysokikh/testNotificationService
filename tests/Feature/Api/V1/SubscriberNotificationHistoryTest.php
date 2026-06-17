<?php

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationBatch;
use App\Models\NotificationStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('returns notifications for subscriber newest first', function () {
    $subscriberId = '+79001234567';

    $olderBatch = NotificationBatch::factory()->create([
        'message' => 'Older message',
        'created_at' => now()->subHour(),
    ]);

    $newerBatch = NotificationBatch::factory()->create([
        'message' => 'Newer message',
        'created_at' => now(),
    ]);

    $older = Notification::factory()->forBatch($olderBatch)->create([
        'subscriber_id' => $subscriberId,
        'status' => NotificationStatus::Sent,
        'created_at' => now()->subHour(),
    ]);

    $newer = Notification::factory()->forBatch($newerBatch)->create([
        'subscriber_id' => $subscriberId,
        'status' => NotificationStatus::Delivered,
        'created_at' => now(),
    ]);

    Notification::factory()->create();

    NotificationStatusHistory::factory()->create([
        'notification_id' => $newer->id,
        'from_status' => NotificationStatus::Queued,
        'to_status' => NotificationStatus::Sent,
        'created_at' => now()->subMinutes(5),
    ]);

    NotificationStatusHistory::factory()->create([
        'notification_id' => $newer->id,
        'from_status' => NotificationStatus::Sent,
        'to_status' => NotificationStatus::Delivered,
        'created_at' => now(),
    ]);

    $response = $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications');

    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.notification_id', $newer->id)
        ->assertJsonPath('data.0.status', 'delivered')
        ->assertJsonPath('data.0.message', 'Newer message')
        ->assertJsonPath('data.1.notification_id', $older->id)
        ->assertJsonPath('data.1.status', 'sent')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.status_history.1.to_status', 'delivered');
});

test('returns notifications for email subscriber', function () {
    $subscriberId = 'alice@example.com';

    Notification::factory()->forBatch(NotificationBatch::factory()->create([
        'channel' => NotificationChannel::Email,
    ]))->create([
        'subscriber_id' => $subscriberId,
        'status' => NotificationStatus::Sent,
    ]);

    $response = $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subscriber_id', $subscriberId);
});

test('returns empty list when subscriber has no notifications', function () {
    $subscriberId = '+79009876543';

    $response = $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications');

    $response->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0);
});

test('filters by status', function () {
    $subscriberId = '+79001234567';

    Notification::factory()->forBatch(NotificationBatch::factory()->create())->create([
        'subscriber_id' => $subscriberId,
        'status' => NotificationStatus::Delivered,
    ]);

    Notification::factory()->forBatch(NotificationBatch::factory()->create())->create([
        'subscriber_id' => $subscriberId,
        'status' => NotificationStatus::Rejected,
    ]);

    $response = $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications?status=delivered');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'delivered');
});

test('validates query parameters', function () {
    $subscriberId = '+79001234567';

    $response = $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications?status=unknown&per_page=0');

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'per_page']);
});

test('rejects invalid subscriber identifier', function () {
    $response = $this->getJson('/api/v1/subscribers/not-a-valid-identifier/notifications');

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['subscriber']);
});

test('supports pagination', function () {
    $subscriberId = 'bob@example.com';

    foreach (range(1, 3) as $index) {
        Notification::factory()->forBatch(NotificationBatch::factory()->create([
            'channel' => NotificationChannel::Email,
            'priority' => NotificationPriority::Marketing,
        ]))->create([
            'subscriber_id' => $subscriberId,
            'created_at' => now()->subMinutes(3 - $index),
        ]);
    }

    $response = $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications?per_page=2&page=2');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.total', 3);
});
