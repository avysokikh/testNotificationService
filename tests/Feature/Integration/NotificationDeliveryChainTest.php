<?php

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Enums\QueueName;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\MocksNotificationProviders;
use Tests\Integration\InteractsWithRabbitMq;

uses(
    InteractsWithRabbitMq::class,
    MocksNotificationProviders::class,
    RefreshDatabase::class,
);

beforeEach(function () {
    if (! integrationServicesAvailable()) {
        $this->markTestSkipped('Integration services (PostgreSQL, RabbitMQ) are not available.');
    }

    $this->setUpRabbitMqTopology();
});

test('sms bulk delivery reaches delivered via consumer', function () {
    $this->mockTwilioSuccess(deliveredImmediately: true);

    $subscriberId = '+79001234567';

    $this->postJson('/api/v1/notifications/bulk', [
        'channel' => NotificationChannel::Sms->value,
        'priority' => NotificationPriority::Critical->value,
        'message' => 'Your code: 4242',
        'subscriber_ids' => [$subscriberId],
    ])->assertAccepted();

    $notification = Notification::query()->where('subscriber_id', $subscriberId)->first();

    expect($notification)->not->toBeNull();

    $this->consumeNotificationJob($notification, QueueName::Critical->value);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Delivered);
    expect($notification->provider_message_id)->not->toBeNull();
});

test('email bulk reaches sent then delivered via webhook', function () {
    $this->mockSendGridSuccess();

    $subscriberId = 'alice@example.com';

    $this->postJson('/api/v1/notifications/bulk', [
        'channel' => NotificationChannel::Email->value,
        'priority' => NotificationPriority::Marketing->value,
        'message' => 'Monthly newsletter',
        'subscriber_ids' => [$subscriberId],
    ])->assertAccepted();

    $notification = Notification::query()->where('subscriber_id', $subscriberId)->first();

    expect($notification)->not->toBeNull();

    $this->consumeNotificationJob($notification, QueueName::Marketing->value);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Sent);

    $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => $notification->provider_message_id,
        'status' => 'delivered',
    ])->assertOk();

    expect($notification->fresh()->status)->toBe(NotificationStatus::Delivered);
});

test('subscriber history returns delivered notification', function () {
    $this->mockTwilioSuccess(deliveredImmediately: true);

    $subscriberId = '+79001234567';

    $this->postJson('/api/v1/notifications/bulk', [
        'channel' => NotificationChannel::Sms->value,
        'priority' => NotificationPriority::Critical->value,
        'message' => 'History check',
        'subscriber_ids' => [$subscriberId],
    ])->assertAccepted();

    $notification = Notification::query()->where('subscriber_id', $subscriberId)->first();

    expect($notification)->not->toBeNull();

    $this->consumeNotificationJob($notification, QueueName::Critical->value);

    $this->getJson('/api/v1/subscribers/'.rawurlencode($subscriberId).'/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'delivered')
        ->assertJsonPath('data.0.message', 'History check');
});

test('bulk idempotency with real database', function () {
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
});
