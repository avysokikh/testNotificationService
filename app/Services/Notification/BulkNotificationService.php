<?php

namespace App\Services\Notification;

use App\Data\BulkNotificationData;
use App\Data\BulkNotificationResult;
use App\Enums\NotificationStatus;
use App\Jobs\SendNotificationJob;
use App\Models\Notification;
use App\Models\NotificationBatch;
use Illuminate\Support\Facades\DB;

class BulkNotificationService
{
    public function __construct(
        private readonly IdempotencyService $idempotency,
        private readonly NotificationStatusService $statusService,
    ) {}

    public function queue(BulkNotificationData $data): BulkNotificationResult
    {
        $wasCreated = false;

        $batch = $this->idempotency->execute(
            $data->idempotencyKey,
            function () use ($data, &$wasCreated) {
                $wasCreated = true;

                return $this->createBatch($data);
            },
        );

        return new BulkNotificationResult($batch, $wasCreated);
    }

    private function createBatch(BulkNotificationData $data): NotificationBatch
    {
        $subscriberIds = array_values(array_unique($data->subscriberIds));

        /** @var array{0: NotificationBatch, 1: list<string>} $result */
        $result = DB::transaction(function () use ($data, $subscriberIds) {
            $batch = NotificationBatch::create([
                'channel' => $data->channel,
                'priority' => $data->priority,
                'message' => $data->message,
                'idempotency_key' => $data->idempotencyKey,
                'total_count' => count($subscriberIds),
            ]);

            $notificationIds = [];

            foreach ($subscriberIds as $subscriberId) {
                $notification = Notification::create([
                    'batch_id' => $batch->id,
                    'subscriber_id' => $subscriberId,
                    'channel' => $data->channel,
                    'priority' => $data->priority,
                    'status' => NotificationStatus::Queued,
                ]);

                $this->statusService->recordQueued($notification);
                $notificationIds[] = $notification->id;
            }

            return [$batch, $notificationIds];
        });

        [$batch, $notificationIds] = $result;

        $queue = $data->priority->queue()->value;

        foreach ($notificationIds as $notificationId) {
            SendNotificationJob::dispatch($notificationId)->onQueue($queue);
        }

        return $batch->fresh();
    }
}
