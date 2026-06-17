<?php

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationBatch;
use App\Services\Notification\NotificationStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('transition from sent to delivered', function () {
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

    expect($notification->fresh()->status)->toBe(NotificationStatus::Delivered);
});
