<?php

use Chkltlabs\Porthole\Support\EnvBoolean;
use Laravel\Mcp\Server\Middleware\ReorderJsonAccept;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Http\Middleware\CheckToken;

$enabled = EnvBoolean::parse(env('PORTHOLE_ENABLED', false), false);

return [
    'enabled' => $enabled,

    'auth' => [
        'http_required' => true,
        'middleware' => [
            ReorderJsonAccept::class,
            'auth:porthole',
            CheckToken::using(Registrar::OAUTH_SCOPE),
        ],
        'guard' => 'porthole',
        'throttle' => '60,1',
    ],

    'oauth' => [
        'enabled' => false,
        'redirect_schemes' => array_values(array_filter(array_map(
            static fn (string $scheme): string => strtolower(trim($scheme)),
            explode(',', (string) env('PORTHOLE_REDIRECT_SCHEMES', '')),
        ))),
    ],

    'writes_enabled' => false,
    'destructive_enabled' => false,
    'stdio' => ['enabled' => false],
];
