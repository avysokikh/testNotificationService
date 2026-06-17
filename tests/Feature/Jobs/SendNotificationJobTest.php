<?php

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
use Tests\Concerns\MocksNotificationProviders;

uses(MocksNotificationProviders::class, RefreshDatabase::class);

function createQueuedNotification(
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

function runSendNotificationJob(Notification $notification): void
{
    SendNotificationJob::dispatchSync($notification->id);
}

test('job sends email and stays sent until webhook', function () {
    Queue::fake([SimulateProviderWebhookJob::class]);
    $this->mockSendGridSuccess();

    $notification = createQueuedNotification(NotificationChannel::Email, 'Welcome aboard');

    runSendNotificationJob($notification);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Sent);
    expect($notification->provider_message_id)->toContain('@parse.notifications.sendgrid.net');
    expect($notification->sent_at)->not->toBeNull();
    expect($notification->delivered_at)->toBeNull();
});

test('job skips missing notification', function () {
    (new SendNotificationJob(Str::uuid()->toString()))->handle(app(NotificationSender::class));

    $this->assertDatabaseCount('notifications', 0);
});

test('job skips already processed notifications', function () {
    $notification = Notification::factory()->sent()->create();

    runSendNotificationJob($notification);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Sent);
    expect($notification->attempts)->toBe(0);
});

test('job marks permanent provider failure as rejected', function () {
    $this->mockTwilioPermanentFail();

    $notification = createQueuedNotification(message: 'Invalid payload');

    runSendNotificationJob($notification);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Rejected);
    expect($notification->attempts)->toBe(1);
    expect($notification->rejected_at)->not->toBeNull();
    expect((string) $notification->last_error)->toContain('Unable to create record');
});

test('job records transient failure and rethrows for retry', function () {
    $this->mockTwilioTransientFail();

    $notification = createQueuedNotification(message: 'Retry later');

    expect(fn () => (new SendNotificationJob($notification->id))->handle(app(NotificationSender::class)))
        ->toThrow(TransientProviderException::class);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Queued);
    expect($notification->attempts)->toBe(1);
    expect($notification->last_error)->not->toBeNull();
});

test('job succeeds on second attempt after transient fail once', function () {
    $this->mockTwilioTransientFailOnce();

    $notification = createQueuedNotification(message: 'Code');
    $sender = app(NotificationSender::class);
    $job = new SendNotificationJob($notification->id);

    expect(fn () => $job->handle($sender))->toThrow(TransientProviderException::class);

    $job->handle($sender);

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Delivered);
    expect($notification->attempts)->toBe(2);
});

test('job sends sms and marks delivered when immediate delivery enabled', function () {
    $this->mockTwilioSuccess(deliveredImmediately: true);

    $notification = createQueuedNotification();

    runSendNotificationJob($notification);

    $fresh = $notification->fresh();

    expect($fresh->status)->toBe(NotificationStatus::Delivered);
    expect((string) $fresh->provider_message_id)->toMatch('/^SM[A-F0-9]{32}$/');
    expect($fresh->delivered_at)->not->toBeNull();
});

test('failed marks notification rejected after retries exhausted', function () {
    $notification = createQueuedNotification(message: 'Retry later');

    (new SendNotificationJob($notification->id))->failed(
        new TransientProviderException('A server error occurred. Error code: 20429'),
    );

    $notification->refresh();

    expect($notification->status)->toBe(NotificationStatus::Rejected);
    expect($notification->rejected_at)->not->toBeNull();
    expect((string) $notification->last_error)->toContain('20429');
});
