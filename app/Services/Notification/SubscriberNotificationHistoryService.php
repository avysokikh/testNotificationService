<?php

namespace App\Services\Notification;

use App\Enums\NotificationStatus;
use App\Models\Notification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class SubscriberNotificationHistoryService
{
    /**
     * @return LengthAwarePaginator<int, Notification>
     */
    public function paginateForSubscriber(
        string $subscriberId,
        int $perPage = 20,
        ?NotificationStatus $status = null,
    ): LengthAwarePaginator {
        return Notification::query()
            ->where('subscriber_id', $subscriberId)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->with([
                'batch',
                'statusHistory' => fn ($query) => $query->orderBy('created_at'),
            ])
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }
}
