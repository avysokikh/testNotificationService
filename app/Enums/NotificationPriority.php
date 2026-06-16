<?php

namespace App\Enums;

enum NotificationPriority: string
{
    case Critical = 'critical';
    case Marketing = 'marketing';

    public function queue(): QueueName
    {
        return match ($this) {
            self::Critical => QueueName::Critical,
            self::Marketing => QueueName::Marketing,
        };
    }
}
