<?php

namespace App\Services\Notification;

use App\Data\ProviderWebhookData;
use App\Enums\NotificationStatus;
use App\Enums\ProviderWebhookStatus;
use App\Models\Notification;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ProviderWebhookService
{
    public function __construct(
        private readonly NotificationSender $sender,
        private readonly NotificationProviderResolver $providers,
    ) {}

    public function process(ProviderWebhookData $data): Notification
    {
        $notification = Notification::query()
            ->where('provider_message_id', $data->providerMessageId)
            ->first();

        if ($notification === null) {
            throw (new ModelNotFoundException)->setModel(Notification::class);
        }

        if ($this->isTerminal($notification->status)) {
            return $notification;
        }

        if ($notification->status !== NotificationStatus::Sent) {
            return $notification;
        }

        $providerName = $this->providers->resolve($notification->channel)->name();

        if ($data->status === ProviderWebhookStatus::Delivered) {
            $this->sender->markDelivered($notification, $providerName, [
                'delivery' => 'webhook',
            ]);
        } else {
            $this->sender->markRejected(
                $notification,
                $data->error ?? 'Rejected by provider.',
                [
                    'provider' => $providerName,
                    'delivery' => 'webhook',
                ],
            );
        }

        return $notification->fresh();
    }

    private function isTerminal(NotificationStatus $status): bool
    {
        return in_array($status, [
            NotificationStatus::Delivered,
            NotificationStatus::Rejected,
        ], true);
    }
}
