<?php

namespace App\Services\Notification\Providers\Mock;

use App\Contracts\Notification\NotificationProvider;
use App\Data\ProviderSendResult;
use App\Enums\NotificationChannel;
use Illuminate\Support\Str;

class MockSendGridEmailProvider implements NotificationProvider
{
    public function name(): string
    {
        return 'sendgrid';
    }

    public function channel(): NotificationChannel
    {
        return NotificationChannel::Email;
    }

    public function send(string $subscriberId, string $message): ProviderSendResult
    {
        $messageId = Str::lower(str_replace('-', '', (string) Str::uuid()))
            .'.'.Str::lower(Str::random(16))
            .'@parse.notifications.sendgrid.net';

        return new ProviderSendResult(
            providerMessageId: $messageId,
            deliveredImmediately: false,
        );
    }
}
