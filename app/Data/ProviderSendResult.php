<?php

namespace App\Data;

readonly class ProviderSendResult
{
    public function __construct(
        public string $providerMessageId,
        public bool $deliveredImmediately = false,
    ) {}
}
