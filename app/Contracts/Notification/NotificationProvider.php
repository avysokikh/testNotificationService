<?php

namespace App\Contracts\Notification;

use App\Data\ProviderSendResult;
use App\Enums\NotificationChannel;

interface NotificationProvider
{
    public function name(): string;

    public function channel(): NotificationChannel;

    public function send(string $subscriberId, string $message): ProviderSendResult;
}
