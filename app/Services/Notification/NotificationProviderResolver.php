<?php

namespace App\Services\Notification;

use App\Contracts\Notification\NotificationProvider;
use App\Enums\NotificationChannel;
use App\Services\Notification\Providers\MockEmailProvider;
use App\Services\Notification\Providers\MockSmsProvider;
use InvalidArgumentException;

class NotificationProviderResolver
{
    public function __construct(
        private readonly MockSmsProvider $smsProvider,
        private readonly MockEmailProvider $emailProvider,
    ) {}

    public function resolve(NotificationChannel $channel): NotificationProvider
    {
        return match ($channel) {
            NotificationChannel::Sms => $this->smsProvider,
            NotificationChannel::Email => $this->emailProvider,
            default => throw new InvalidArgumentException("Unsupported channel [{$channel->value}]."),
        };
    }
}
