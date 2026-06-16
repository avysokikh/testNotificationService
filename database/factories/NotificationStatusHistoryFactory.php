<?php

namespace Database\Factories;

use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationStatusHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationStatusHistory>
 */
class NotificationStatusHistoryFactory extends Factory
{
    protected $model = NotificationStatusHistory::class;

    public function definition(): array
    {
        return [
            'notification_id' => Notification::factory(),
            'from_status' => null,
            'to_status' => NotificationStatus::Queued,
            'meta' => null,
            'created_at' => now(),
        ];
    }
}
