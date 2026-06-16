<?php

namespace App\Data;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;

readonly class BulkNotificationData
{
    /**
     * @param  list<string>  $subscriberIds
     */
    public function __construct(
        public NotificationChannel $channel,
        public NotificationPriority $priority,
        public string $message,
        public array $subscriberIds,
        public ?string $idempotencyKey = null,
    ) {}
}
