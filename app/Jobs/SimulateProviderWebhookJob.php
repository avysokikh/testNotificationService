<?php

namespace App\Jobs;

use App\Data\ProviderWebhookData;
use App\Enums\ProviderWebhookStatus;
use App\Models\Notification;
use App\Services\Notification\ProviderWebhookService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SimulateProviderWebhookJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $notificationId) {}

    public function handle(ProviderWebhookService $webhook): void
    {
        $notification = Notification::query()->find($this->notificationId);

        if ($notification === null || $notification->provider_message_id === null) {
            return;
        }

        $webhook->process(new ProviderWebhookData(
            providerMessageId: $notification->provider_message_id,
            status: ProviderWebhookStatus::Delivered,
        ));
    }
}
