<?php

namespace App\Http\Controllers\Api\V1;

use App\Data\BulkNotificationData;
use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BulkNotificationRequest;
use App\Http\Resources\NotificationBatchResource;
use App\Services\Notification\BulkNotificationService;
use Illuminate\Http\JsonResponse;

class BulkNotificationController extends Controller
{
    public function __construct(
        private readonly BulkNotificationService $bulkNotifications,
    ) {}

    public function __invoke(BulkNotificationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->bulkNotifications->queue(new BulkNotificationData(
            channel: NotificationChannel::from($validated['channel']),
            priority: NotificationPriority::from($validated['priority']),
            message: $validated['message'],
            subscriberIds: $validated['subscriber_ids'],
            idempotencyKey: $request->header('Idempotency-Key'),
        ));

        return (new NotificationBatchResource($result->batch))
            ->response()
            ->setStatusCode($result->wasCreated ? 202 : 200);
    }
}
