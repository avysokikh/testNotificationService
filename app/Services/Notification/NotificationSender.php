<?php

namespace App\Services\Notification;

use App\Data\ProviderSendResult;
use App\Enums\NotificationStatus;
use App\Exceptions\Notification\PermanentProviderException;
use App\Exceptions\Notification\TransientProviderException;
use App\Jobs\SimulateProviderWebhookJob;
use App\Models\Notification;

class NotificationSender
{
    public function __construct(
        private readonly NotificationProviderResolver $providers,
        private readonly NotificationStatusService $statusService,
    ) {}

    public function send(Notification $notification): void
    {
        $notification->refresh();

        if ($this->isAlreadyProcessed($notification->status)) {
            return;
        }

        $batch = $notification->batch;

        if ($batch === null) {
            $this->markRejected($notification, 'Notification batch not found.');

            return;
        }

        $notification->increment('attempts');

        try {
            $provider = $this->providers->resolve($notification->channel);
            $result = $provider->send($notification->subscriber_id, $batch->message);

            $notification->update([
                'provider_message_id' => $result->providerMessageId,
                'sent_at' => now(),
                'last_error' => null,
            ]);

            $this->statusService->transition($notification->fresh(), NotificationStatus::Sent, [
                'provider' => $provider->name(),
                'provider_message_id' => $result->providerMessageId,
            ]);

            if ($result->deliveredImmediately) {
                $this->markDelivered($notification->fresh(), $provider->name(), [
                    'delivery' => 'immediate',
                ]);
            } else {
                $this->scheduleProviderWebhook($notification->fresh());
            }
        } catch (PermanentProviderException $exception) {
            $this->markRejected($notification->fresh(), $exception->getMessage());
        } catch (TransientProviderException $exception) {
            $notification->update(['last_error' => $exception->getMessage()]);

            throw $exception;
        }
    }

    public function markDelivered(
        Notification $notification,
        string $providerName,
        array $meta = [],
    ): void {
        $notification->refresh();

        if ($this->isTerminal($notification->status)) {
            return;
        }

        $notification->update(['delivered_at' => now()]);

        $this->statusService->transition($notification->fresh(), NotificationStatus::Delivered, array_merge([
            'provider' => $providerName,
        ], $meta));
    }

    public function markRejected(
        Notification $notification,
        string $reason,
        array $meta = [],
    ): void {
        $notification->refresh();

        if ($this->isTerminal($notification->status)) {
            return;
        }

        $notification->update([
            'last_error' => $reason,
            'rejected_at' => now(),
        ]);

        $this->statusService->transition($notification->fresh(), NotificationStatus::Rejected, array_merge([
            'error' => $reason,
        ], $meta));
    }

    private function scheduleProviderWebhook(Notification $notification): void
    {
        $delay = (int) config('notifications.providers.sendgrid.webhook_delay_seconds', 2);

        SimulateProviderWebhookJob::dispatch($notification->id)
            ->delay(now()->addSeconds($delay));
    }

    private function isAlreadyProcessed(NotificationStatus $status): bool
    {
        return in_array($status, [
            NotificationStatus::Sent,
            NotificationStatus::Delivered,
            NotificationStatus::Rejected,
        ], true);
    }

    private function isTerminal(NotificationStatus $status): bool
    {
        return in_array($status, [
            NotificationStatus::Delivered,
            NotificationStatus::Rejected,
        ], true);
    }
}
