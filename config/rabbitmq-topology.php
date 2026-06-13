<?php

return [

    'exchange' => env('RABBITMQ_EXCHANGE', 'notifications.exchange'),

    'exchange_type' => env('RABBITMQ_EXCHANGE_TYPE', 'topic'),

    'dlx' => env('RABBITMQ_DLX', 'notifications.dlx'),

    'queues' => [
        'critical' => [
            'name' => 'notification.critical',
            'routing_key' => 'notification.critical',
            'max_priority' => 10,
            'dlx_routing_key' => 'failed.notification.critical',
        ],
        'marketing' => [
            'name' => 'notification.marketing',
            'routing_key' => 'notification.marketing',
            'max_priority' => null,
            'dlx_routing_key' => 'failed.notification.marketing',
        ],
        'failed' => [
            'name' => 'notification.failed',
            'dlx_bindings' => [
                'failed.notification.critical',
                'failed.notification.marketing',
            ],
        ],
    ],

];
