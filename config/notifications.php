<?php

return [

    'webhook' => [
        'token' => env('WEBHOOK_TOKEN'),
    ],

    'providers' => [
        'mode' => env('NOTIFICATION_PROVIDERS_MODE', 'mock'),

        'twilio' => [
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            'from' => env('TWILIO_FROM', '+15551234567'),
            'immediate_delivery' => filter_var(env('TWILIO_IMMEDIATE_DELIVERY', false), FILTER_VALIDATE_BOOL),
        ],

        'sendgrid' => [
            'api_key' => env('SENDGRID_API_KEY'),
            'from' => env('SENDGRID_FROM', 'noreply@example.com'),
            'from_name' => env('SENDGRID_FROM_NAME', env('APP_NAME', 'Notification Service')),
            'subject' => env('SENDGRID_SUBJECT', 'Notification'),
            'webhook_delay_seconds' => (int) env('SENDGRID_WEBHOOK_DELAY_SECONDS', 2),
        ],
    ],

];
