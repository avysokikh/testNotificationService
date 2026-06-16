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
        $notification = Notification::query()
            ->with('batch')
            ->find($this->notificationId);

        if ($notification === null || $notification->provider_message_id === null) {
            return;
        }

        $message = $notification->batch?->message ?? '';
        $rejected = str_contains($message, '[WEBHOOK_REJECT]');

        $webhook->process(new ProviderWebhookData(
            providerMessageId: $notification->provider_message_id,
            status: $rejected ? ProviderWebhookStatus::Rejected : ProviderWebhookStatus::Delivered,
            error: $rejected ? 'Delivery failed (mock provider webhook).' : null,
        ));
    }
}
