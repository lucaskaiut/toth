<?php

return [
    'driver' => env('WHATSAPP_DRIVER', 'evolution'),
    'base_url' => env('WHATSAPP_BASE_URL', 'http://localhost:8080'),
    'api_key' => env('WHATSAPP_API_KEY', ''),
    'timeout' => (int) env('WHATSAPP_TIMEOUT', 30),
    'webhook_token' => env('WHATSAPP_WEBHOOK_TOKEN', ''),
    'webhook_events' => [
        'MESSAGES_UPSERT',
        'MESSAGES_UPDATE',
        'CONNECTION_UPDATE',
        'SEND_MESSAGE',
    ],
    'meta' => [
        'graph_url' => env('WHATSAPP_META_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('WHATSAPP_META_GRAPH_VERSION', 'v22.0'),
        'access_token' => env('WHATSAPP_META_ACCESS_TOKEN', ''),
        'app_secret' => env('WHATSAPP_META_APP_SECRET', ''),
        'verify_token' => env('WHATSAPP_META_VERIFY_TOKEN', ''),
    ],
];
