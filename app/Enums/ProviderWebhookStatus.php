<?php

namespace App\Enums;

enum ProviderWebhookStatus: string
{
    case Delivered = 'delivered';
    case Rejected = 'rejected';
}
