<?php

namespace App\Data;

use App\Models\NotificationBatch;

readonly class BulkNotificationResult
{
    public function __construct(
        public NotificationBatch $batch,
        public bool $wasCreated,
    ) {}
}
