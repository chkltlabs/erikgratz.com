<?php

use Chkltlabs\Porthole\Support\EnvBoolean;

$enabled = EnvBoolean::parse(env('PORTHOLE_ENABLED', false), false);

return [
    'enabled' => $enabled,

    'auth' => [
        'http_required' => true,
        'middleware' => [],
        'throttle' => '60,1',
    ],

    'oauth' => [
        'enabled' => $enabled,
        'allow_non_local' => $enabled,
        'dynamic_registration' => false,
        'prefix' => 'porthole/oauth',
        'web_guard' => 'web',
        'login' => 'filament.admin.auth.login',
        'filament_panel' => 'admin',
    ],

    'writes_enabled' => false,
    'destructive_enabled' => false,
    'stdio' => ['enabled' => false],
];
