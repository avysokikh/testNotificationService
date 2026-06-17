<?php

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Jobs\SimulateProviderWebhookJob;
use App\Models\Notification;
use App\Models\NotificationBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function sentWebhookNotification(array $overrides = []): Notification
{
    $batch = NotificationBatch::factory()->create([
        'channel' => NotificationChannel::Email,
        'priority' => NotificationPriority::Marketing,
        'message' => 'Welcome aboard',
    ]);

    return Notification::factory()->forBatch($batch)->create(array_merge([
        'status' => NotificationStatus::Sent,
        'provider_message_id' => 'email-'.Str::uuid()->toString(),
        'sent_at' => now(),
    ], $overrides));
}

test('webhook marks notification delivered', function () {
    $notification = sentWebhookNotification();

    $response = $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => $notification->provider_message_id,
        'status' => 'delivered',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.notification_id', $notification->id)
        ->assertJsonPath('data.status', 'delivered');

    expect($notification->fresh()->delivered_at)->not->toBeNull();
});

test('webhook marks notification rejected', function () {
    $notification = sentWebhookNotification();

    $response = $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => $notification->provider_message_id,
        'status' => 'rejected',
        'error' => 'Mailbox does not exist',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.last_error', 'Mailbox does not exist');

    expect($notification->fresh()->rejected_at)->not->toBeNull();
});

test('webhook is idempotent for terminal status', function () {
    $notification = sentWebhookNotification([
        'status' => NotificationStatus::Delivered,
        'delivered_at' => now(),
    ]);

    $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => $notification->provider_message_id,
        'status' => 'rejected',
        'error' => 'Too late',
    ])->assertOk()
        ->assertJsonPath('data.status', 'delivered');
});

test('webhook returns not found for unknown provider message id', function () {
    $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => 'missing-id',
        'status' => 'delivered',
    ])->assertNotFound();
});

test('webhook validates payload', function () {
    $this->postJson('/api/v1/webhooks/provider', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['provider_message_id', 'status']);
});

test('webhook requires token when configured', function () {
    config(['notifications.webhook.token' => 'secret-token']);

    $notification = sentWebhookNotification();

    $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => $notification->provider_message_id,
        'status' => 'delivered',
    ])->assertUnauthorized();

    $this->postJson('/api/v1/webhooks/provider', [
        'provider_message_id' => $notification->provider_message_id,
        'status' => 'delivered',
    ], [
        'X-Webhook-Token' => 'secret-token',
    ])->assertOk();
});

test('simulated provider webhook job completes email delivery', function () {
    $batch = NotificationBatch::factory()->create([
        'channel' => NotificationChannel::Email,
        'message' => 'Campaign email',
    ]);

    $notification = Notification::factory()->forBatch($batch)->create([
        'status' => NotificationStatus::Sent,
        'provider_message_id' => 'email-'.Str::uuid()->toString(),
        'sent_at' => now(),
    ]);

    SimulateProviderWebhookJob::dispatchSync($notification->id);

    expect($notification->fresh()->status)->toBe(NotificationStatus::Delivered);
});
