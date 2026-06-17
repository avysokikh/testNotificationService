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

test('critical queue is processed while marketing remains queued', function () {
    $this->mockTwilioSuccess(deliveredImmediately: true);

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

    $critical = Notification::query()
        ->where('subscriber_id', $criticalSubscriberId)
        ->first();

    expect($critical)->not->toBeNull();

    $this->consumeNotificationJob($critical, QueueName::Critical->value);

    $critical->refresh();

    expect($critical->status)->toBe(NotificationStatus::Delivered);

    expect(Notification::query()
        ->whereIn('subscriber_id', $marketingSubscriberIds)
        ->where('status', NotificationStatus::Queued)
        ->count())->toBe(5);

    $marketingNotification = Notification::query()
        ->whereIn('subscriber_id', $marketingSubscriberIds)
        ->orderBy('created_at')
        ->first();

    expect($marketingNotification)->not->toBeNull();

    $this->consumeNotificationJob($marketingNotification, QueueName::Marketing->value);

    expect(Notification::query()
        ->whereIn('subscriber_id', $marketingSubscriberIds)
        ->where('status', NotificationStatus::Delivered)
        ->count())->toBe(1);
});

test('transient failure retries through rabbitmq then succeeds', function () {
    $this->mockTwilioTransientFailOnce();

    $subscriberId = '+79001234567';

    $this->postJson('/api/v1/notifications/bulk', [
        'channel' => NotificationChannel::Sms->value,
        'priority' => NotificationPriority::Critical->value,
        'message' => 'Retry code',
        'subscriber_ids' => [$subscriberId],
    ])->assertAccepted();

    $notification = Notification::query()
        ->where('subscriber_id', $subscriberId)
        ->first();

    expect($notification)->not->toBeNull();

    $this->consumeNotificationJob($notification, QueueName::Critical->value);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Queued);
    expect($notification->attempts)->toBe(1);
    expect($notification->last_error)->not->toBeNull();

    $this->consumeUntilStatus($notification, QueueName::Critical->value, NotificationStatus::Delivered);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Delivered);
    expect($notification->attempts)->toBe(2);
    expect($notification->last_error)->toBeNull();
});

test('permanent failure marks notification rejected via consumer', function () {
    $this->mockTwilioPermanentFail();

    $subscriberId = '+79007654321';

    $this->postJson('/api/v1/notifications/bulk', [
        'channel' => NotificationChannel::Sms->value,
        'priority' => NotificationPriority::Critical->value,
        'message' => 'Invalid number',
        'subscriber_ids' => [$subscriberId],
    ])->assertAccepted();

    $notification = Notification::query()
        ->where('subscriber_id', $subscriberId)
        ->first();

    expect($notification)->not->toBeNull();

    $this->consumeNotificationJob($notification, QueueName::Critical->value);

    $notification->refresh();
    expect($notification->status)->toBe(NotificationStatus::Rejected);
    expect($notification->attempts)->toBe(1);
    expect($notification->rejected_at)->not->toBeNull();
    expect(strtolower((string) $notification->last_error))->toContain('unable to create record');
});

test('email webhook reject marks notification rejected end to end', function () {
    $this->mockSendGridSuccess();

    $subscriberId = 'bounce@example.com';

    $this->postJson('/api/v1/notifications/bulk', [
        'channel' => NotificationChannel::Email->value,
        'priority' => NotificationPriority::Marketing->value,
        'message' => 'Bounce',
        'subscriber_ids' => [$subscriberId],
    ])->assertAccepted();

    $notification = Notification::query()
        ->where('subscriber_id', $subscriberId)
        ->first();

    expect($notification)->not->toBeNull();

    $this->consumeNotificationJob($notification, QueueName::Marketing->value);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Sent);

    $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => $notification->provider_message_id,
        'status' => 'rejected',
        'error' => 'Mailbox does not exist',
    ])->assertOk();

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Rejected);
    expect($notification->last_error)->toBe('Mailbox does not exist');
});

test('idempotency does not enqueue duplicate rabbitmq jobs', function () {
    $this->mockTwilioSuccess(deliveredImmediately: true);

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

    $notification = Notification::query()
        ->where('subscriber_id', $subscriberId)
        ->first();

    expect($notification)->not->toBeNull();

    $this->consumeNotificationJob($notification, QueueName::Critical->value);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Delivered);
    expect(Notification::query()->count())->toBe(1);
});
