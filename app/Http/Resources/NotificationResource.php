<?php

namespace App\Http\Resources;

use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Notification */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'notification_id' => $this->id,
            'batch_id' => $this->batch_id,
            'subscriber_id' => $this->subscriber_id,
            'channel' => $this->channel->value,
            'priority' => $this->priority->value,
            'status' => $this->status->value,
            'message' => $this->whenLoaded('batch', fn () => $this->batch?->message),
            'provider_message_id' => $this->provider_message_id,
            'attempts' => $this->attempts,
            'last_error' => $this->last_error,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'status_history' => NotificationStatusHistoryResource::collection(
                $this->whenLoaded('statusHistory'),
            ),
        ];
    }
}
