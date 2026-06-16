<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\NotificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SubscriberNotificationHistoryRequest;
use App\Http\Resources\NotificationResource;
use App\Services\Notification\SubscriberNotificationHistoryService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SubscriberNotificationHistoryController extends Controller
{
    public function __construct(
        private readonly SubscriberNotificationHistoryService $history,
    ) {}

    public function __invoke(
        string $subscriber,
        SubscriberNotificationHistoryRequest $request,
    ): AnonymousResourceCollection {
        $validated = $request->validated();

        $status = isset($validated['status'])
            ? NotificationStatus::from($validated['status'])
            : null;

        $notifications = $this->history->paginateForSubscriber(
            subscriberId: $subscriber,
            perPage: $validated['per_page'] ?? 20,
            status: $status,
        );

        return NotificationResource::collection($notifications);
    }
}
