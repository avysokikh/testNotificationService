<?php

namespace App\Enums;

enum QueueName: string
{
    case Critical = 'notification.critical';
    case Marketing = 'notification.marketing';
    case Failed = 'notification.failed';

    public function routingKey(): string
    {
        return $this->value;
    }

    public function deadLetterRoutingKey(): string
    {
        return 'failed.'.$this->value;
    }
}
