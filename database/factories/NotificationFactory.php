<?php

namespace Database\Factories;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Models\NotificationBatch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Notification>
 */
class NotificationFactory extends Factory
{
    protected $model = Notification::class;

    public function definition(): array
    {
        return [
            'batch_id' => NotificationBatch::factory(),
            'subscriber_id' => '+'.fake()->numerify('79#########'),
            'channel' => NotificationChannel::Sms,
            'priority' => NotificationPriority::Marketing,
            'status' => NotificationStatus::Queued,
            'provider_message_id' => null,
            'attempts' => 0,
            'last_error' => null,
            'sent_at' => null,
            'delivered_at' => null,
            'rejected_at' => null,
        ];
    }

    public function forBatch(NotificationBatch $batch): static
    {
        return $this->state(fn () => [
            'batch_id' => $batch->id,
            'channel' => $batch->channel,
            'priority' => $batch->priority,
            'subscriber_id' => $batch->channel === NotificationChannel::Email
                ? fake()->safeEmail()
                : '+'.fake()->numerify('79#########'),
        ]);
    }

    public function sent(): static
    {
        return $this->state(fn () => [
            'status' => NotificationStatus::Sent,
            'provider_message_id' => Str::uuid()->toString(),
            'sent_at' => now(),
        ]);
    }
}
