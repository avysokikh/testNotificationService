<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Services\Notification\NotificationSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class SendNotificationJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120, 300];

    public function __construct(public readonly string $notificationId)
    {
        if (filter_var(env('RUN_INTEGRATION_TESTS', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->backoff = [0, 0, 0, 0, 0];
        }
    }

    public function handle(NotificationSender $sender): void
    {
        $notification = Notification::query()->find($this->notificationId);

        if ($notification === null) {
            return;
        }

        $sender->send($notification);
    }

    public function failed(?Throwable $exception): void
    {
        $notification = Notification::query()->find($this->notificationId);

        if ($notification === null) {
            return;
        }

        app(NotificationSender::class)->markRejected(
            $notification,
            $exception?->getMessage() ?? 'Notification job failed after maximum retries.',
        );
    }
}
