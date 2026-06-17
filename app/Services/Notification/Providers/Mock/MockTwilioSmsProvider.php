<?php

namespace App\Services\Notification\Providers\Mock;

use App\Contracts\Notification\NotificationProvider;
use App\Data\ProviderSendResult;
use App\Enums\NotificationChannel;
use Illuminate\Support\Str;

class MockTwilioSmsProvider implements NotificationProvider
{
    public function name(): string
    {
        return 'twilio';
    }

    public function channel(): NotificationChannel
    {
        return NotificationChannel::Sms;
    }

    public function send(string $subscriberId, string $message): ProviderSendResult
    {
        $messageId = 'SM'.strtoupper(str_replace('-', '', (string) Str::uuid()));

        return new ProviderSendResult(
            providerMessageId: $messageId,
            deliveredImmediately: (bool) config('notifications.providers.twilio.immediate_delivery', false),
        );
    }
}
