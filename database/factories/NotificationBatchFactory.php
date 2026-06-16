<?php

namespace Database\Factories;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Models\NotificationBatch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<NotificationBatch>
 */
class NotificationBatchFactory extends Factory
{
    protected $model = NotificationBatch::class;

    public function definition(): array
    {
        return [
            'channel' => NotificationChannel::Sms,
            'priority' => NotificationPriority::Marketing,
            'message' => fake()->sentence(),
            'idempotency_key' => null,
            'total_count' => 0,
        ];
    }

    public function critical(): static
    {
        return $this->state(fn () => [
            'priority' => NotificationPriority::Critical,
        ]);
    }

    public function withIdempotencyKey(?string $key = null): static
    {
        return $this->state(fn () => [
            'idempotency_key' => $key ?? Str::uuid()->toString(),
        ]);
    }
}
