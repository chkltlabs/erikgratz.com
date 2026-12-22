<?php

namespace App\Http\Controllers;

use Chkltlabs\Porthole\Oauth\RedirectUri;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Mcp\Server\Registrar;

final class RegisterPortholeClient extends OAuthRegisterController
{
    protected function grantMcpScope(mixed $client): void
    {
        $client->forceFill(['scopes' => [Registrar::OAUTH_SCOPE]])->save();
    }

    protected function isValidRedirectUri(string $value): bool
    {
        return RedirectUri::allowed($value) && parent::isValidRedirectUri($value);
    }
}
