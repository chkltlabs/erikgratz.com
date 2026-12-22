<?php

namespace App\Http\Controllers;

use Chkltlabs\Porthole\Oauth\RedirectUri;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

final class RegisterPortholeClient extends OAuthRegisterController
{
    protected function isValidRedirectUri(string $value): bool
    {
        return RedirectUri::allowed($value) && parent::isValidRedirectUri($value);
    }
}
