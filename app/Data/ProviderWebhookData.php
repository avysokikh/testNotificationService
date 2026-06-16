<?php

namespace App\Data;

use App\Enums\ProviderWebhookStatus;

readonly class ProviderWebhookData
{
    public function __construct(
        public string $providerMessageId,
        public ProviderWebhookStatus $status,
        public ?string $error = null,
    ) {}
}
