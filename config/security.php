<?php

return [
    'enabled' => env('SECURITY_ENABLED', false),
    'contact' => env('SECURITY_CONTACT', false),
    'fit' => env('SECURITY_FIT', false),
    'budget' => env('SECURITY_BUDGET', false),
    'session_limit' => (int) env('SECURITY_SESSION_LIMIT', 30),
    'client_limit' => (int) env('SECURITY_CLIENT_LIMIT', 100),
    'daily_limit' => (int) env('SECURITY_DAILY_LIMIT', 500),
    'identity' => env('SECURITY_DECOY_EMAIL'),
    'artifact' => env('SECURITY_ARTIFACT', false),
    'public' => env('SECURITY_PUBLIC_DECOY', false),
    'notice' => env('SECURITY_NOTICE', false),
    'slack' => env('SECURITY_SLACK_WEBHOOK_URL'),
    'queue' => env('SECURITY_QUEUE_CONNECTION', 'redis'),
    'expires' => env('SECURITY_EXPIRES', '2027-11-30'),
];
