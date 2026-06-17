<?php

namespace Tests\Integration;

use App\Enums\NotificationStatus;
use App\Models\Notification;
use App\Services\RabbitMQ\TopologySetup;
use Illuminate\Support\Facades\Artisan;

/**
 * @mixin \Illuminate\Foundation\Testing\TestCase
 */
trait InteractsWithRabbitMq
{
    protected function setUpRabbitMqTopology(): void
    {
        Artisan::call('rabbitmq:setup-topology');
        app(TopologySetup::class)->purgeQueues();
    }

    protected function consumeOneJob(string $queue): void
    {
        $exitCode = Artisan::call('rabbitmq:consume', [
            'connection' => 'rabbitmq',
            '--name' => 'integration-test-'.uniqid(),
            '--queue' => $queue,
            '--once' => true,
            '--tries' => 5,
            '--timeout' => 90,
        ]);

        if ($exitCode !== 0) {
            $this->fail('rabbitmq:consume failed: '.Artisan::output());
        }
    }

    protected function consumeNotificationJob(Notification $notification, string $queue, int $maxAttempts = 15): void
    {
        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($this->notificationJobWasHandled($notification)) {
                return;
            }

            $this->consumeOneJob($queue);
        }

        $notification->refresh();

        $this->fail(sprintf(
            'Notification %s was not processed after %d consume attempts (status=%s, attempts=%d).',
            $notification->id,
            $maxAttempts,
            $notification->status->value,
            $notification->attempts,
        ));
    }

    protected function consumeJobs(string $queue, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->consumeOneJob($queue);
        }
    }

    protected function consumeUntilStatus(
        Notification $notification,
        string $queue,
        NotificationStatus $status,
        int $maxAttempts = 15,
    ): void {
        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $notification->refresh();

            if ($notification->status === $status) {
                return;
            }

            $this->consumeOneJob($queue);
        }

        $notification->refresh();

        $this->fail(sprintf(
            'Notification %s did not reach status [%s] after %d consume attempts (status=%s, attempts=%d).',
            $notification->id,
            $status->value,
            $maxAttempts,
            $notification->status->value,
            $notification->attempts,
        ));
    }

    private function notificationJobWasHandled(Notification $notification): bool
    {
        $fresh = $notification->fresh();

        if ($fresh === null) {
            return false;
        }

        return $fresh->attempts > 0 || $fresh->status !== NotificationStatus::Queued;
    }
}
