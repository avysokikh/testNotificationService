<?php

namespace Tests\Feature\Api\V1;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Jobs\SimulateProviderWebhookJob;
use App\Models\Notification;
use App\Models\NotificationBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProviderWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function sentNotification(array $overrides = []): Notification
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

    public function test_webhook_marks_notification_delivered(): void
    {
        $notification = $this->sentNotification();

        $response = $this->postJson('/api/v1/webhooks/provider', [
            'provider_message_id' => $notification->provider_message_id,
            'status' => 'delivered',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.notification_id', $notification->id)
            ->assertJsonPath('data.status', 'delivered');

        $this->assertNotNull($notification->fresh()->delivered_at);
    }

    public function test_webhook_marks_notification_rejected(): void
    {
        $notification = $this->sentNotification();

        $response = $this->postJson('/api/v1/webhooks/provider', [
            'provider_message_id' => $notification->provider_message_id,
            'status' => 'rejected',
            'error' => 'Mailbox does not exist',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.last_error', 'Mailbox does not exist');

        $this->assertNotNull($notification->fresh()->rejected_at);
    }

    public function test_webhook_is_idempotent_for_terminal_status(): void
    {
        $notification = $this->sentNotification([
            'status' => NotificationStatus::Delivered,
            'delivered_at' => now(),
        ]);

        $this->postJson('/api/v1/webhooks/provider', [
            'provider_message_id' => $notification->provider_message_id,
            'status' => 'rejected',
            'error' => 'Too late',
        ])->assertOk()
            ->assertJsonPath('data.status', 'delivered');
    }

    public function test_webhook_returns_not_found_for_unknown_provider_message_id(): void
    {
        $this->postJson('/api/v1/webhooks/provider', [
            'provider_message_id' => 'missing-id',
            'status' => 'delivered',
        ])->assertNotFound();
    }

    public function test_webhook_validates_payload(): void
    {
        $this->postJson('/api/v1/webhooks/provider', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['provider_message_id', 'status']);
    }

    public function test_webhook_requires_token_when_configured(): void
    {
        config(['notifications.webhook.token' => 'secret-token']);

        $notification = $this->sentNotification();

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
    }

    public function test_simulated_provider_webhook_job_completes_email_delivery(): void
    {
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

        $this->assertSame(NotificationStatus::Delivered, $notification->fresh()->status);
    }

    public function test_simulated_provider_webhook_job_can_reject_via_message_marker(): void
    {
        $batch = NotificationBatch::factory()->create([
            'channel' => NotificationChannel::Email,
            'message' => 'Bounce [WEBHOOK_REJECT]',
        ]);

        $notification = Notification::factory()->forBatch($batch)->create([
            'status' => NotificationStatus::Sent,
            'provider_message_id' => 'email-'.Str::uuid()->toString(),
            'sent_at' => now(),
        ]);

        SimulateProviderWebhookJob::dispatchSync($notification->id);

        $this->assertSame(NotificationStatus::Rejected, $notification->fresh()->status);
    }
}
