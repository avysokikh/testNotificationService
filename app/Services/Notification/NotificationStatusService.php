<?php

namespace App\Services\Notification;

use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationStatusHistory;

class NotificationStatusService
{
    public function recordQueued(Notification $notification, ?array $meta = null): void
    {
        $this->record($notification, null, NotificationStatus::Queued, $meta);
    }

    public function transition(
        Notification $notification,
        NotificationStatus $to,
        ?array $meta = null,
    ): void {
        $this->record($notification, $notification->status, $to, $meta);
    }

    private function record(
        Notification $notification,
        ?NotificationStatus $from,
        NotificationStatus $to,
        ?array $meta,
    ): void {
        if ($from === $to) {
            return;
        }

        $notification->update(['status' => $to]);

        NotificationStatusHistory::create([
            'notification_id' => $notification->id,
            'from_status' => $from,
            'to_status' => $to,
            'meta' => $meta,
            'created_at' => now(),
        ]);
    }
}
