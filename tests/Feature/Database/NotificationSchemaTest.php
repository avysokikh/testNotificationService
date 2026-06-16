<?php

namespace Tests\Feature\Database;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationBatch;
use App\Models\NotificationStatusHistory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NotificationSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_tables_exist(): void
    {
        $this->assertTrue(Schema::hasTable('notification_batches'));
        $this->assertTrue(Schema::hasTable('notifications'));
        $this->assertTrue(Schema::hasTable('notification_status_history'));

        $this->assertTrue(Schema::hasColumns('notification_batches', [
            'id', 'channel', 'priority', 'message', 'idempotency_key', 'total_count', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('notifications', [
            'id', 'batch_id', 'subscriber_id', 'channel', 'priority', 'status',
            'provider_message_id', 'attempts', 'last_error',
            'sent_at', 'delivered_at', 'rejected_at', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('notification_status_history', [
            'id', 'notification_id', 'from_status', 'to_status', 'meta', 'created_at',
        ]));
    }

    public function test_can_persist_batch_with_notifications_and_status_history(): void
    {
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

        $this->assertSame(NotificationChannel::Email, $batch->channel);
        $this->assertSame(NotificationPriority::Critical, $batch->priority);
        $this->assertCount(2, $batch->notifications);
        $this->assertSame(NotificationStatus::Sent, $second->fresh()->status);
        $this->assertSame('provider-1', $second->provider_message_id);
        $this->assertCount(1, $second->fresh()->statusHistory);
    }

    public function test_idempotency_key_must_be_unique_per_batch(): void
    {
        NotificationBatch::factory()->withIdempotencyKey('duplicate-key')->create();

        $this->expectException(QueryException::class);

        NotificationBatch::factory()->withIdempotencyKey('duplicate-key')->create();
    }

    public function test_subscriber_must_be_unique_within_batch(): void
    {
        $batch = NotificationBatch::factory()->create();
        $subscriberId = '+79001234567';

        Notification::factory()->forBatch($batch)->create([
            'subscriber_id' => $subscriberId,
        ]);

        $this->expectException(QueryException::class);

        Notification::factory()->forBatch($batch)->create([
            'subscriber_id' => $subscriberId,
        ]);
    }

    public function test_same_subscriber_can_exist_in_different_batches(): void
    {
        $subscriberId = '+79001234567';

        Notification::factory()->create(['subscriber_id' => $subscriberId]);
        Notification::factory()->create(['subscriber_id' => $subscriberId]);

        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_deleting_batch_cascades_to_notifications_and_history(): void
    {
        $batch = NotificationBatch::factory()->create();
        $notification = Notification::factory()->forBatch($batch)->create();

        NotificationStatusHistory::factory()->create([
            'notification_id' => $notification->id,
            'to_status' => NotificationStatus::Queued,
        ]);

        $batch->delete();

        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_status_history', 0);
    }

    public function test_subscriber_notifications_can_be_queried_by_subscriber_id(): void
    {
        $subscriberId = '+79001234567';

        Notification::factory()->count(3)->create([
            'subscriber_id' => $subscriberId,
        ]);

        Notification::factory()->count(2)->create();

        $results = Notification::query()
            ->where('subscriber_id', $subscriberId)
            ->orderByDesc('created_at')
            ->get();

        $this->assertCount(3, $results);
        $this->assertTrue($results->every(fn (Notification $n) => $n->subscriber_id === $subscriberId));
    }
}
