<?php

namespace Tests\Unit\Services\Notification;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationBatch;
use App\Services\Notification\NotificationStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationStatusServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_transition_from_sent_to_delivered(): void
    {
        $batch = NotificationBatch::create([
            'channel' => NotificationChannel::Sms,
            'priority' => NotificationPriority::Critical,
            'message' => 'hello',
            'idempotency_key' => null,
            'total_count' => 1,
        ]);

        $notification = Notification::create([
            'batch_id' => $batch->id,
            'subscriber_id' => '+79001234567',
            'channel' => NotificationChannel::Sms,
            'priority' => NotificationPriority::Critical,
            'status' => NotificationStatus::Sent,
        ]);

        app(NotificationStatusService::class)->transition(
            $notification->fresh(),
            NotificationStatus::Delivered,
        );

        $this->assertSame(NotificationStatus::Delivered, $notification->fresh()->status);
    }
}
