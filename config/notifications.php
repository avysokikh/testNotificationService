<?php

return [

    'webhook' => [
        'token' => env('WEBHOOK_TOKEN'),
    ],

    'mock' => [
        'sms_immediate_delivery' => env('MOCK_SMS_IMMEDIATE_DELIVERY', true),
        'email_webhook_delay_seconds' => env('MOCK_EMAIL_WEBHOOK_DELAY_SECONDS', 2),
    ],

];
