<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PassportApiTest extends TestCase
{
    #[Test]
    public function profile_access_requires_a_passport_bearer_token(): void
    {
        $this->configurePassportKeys();
        $user = User::factory()->create(['monthly_pay' => 1350]);

        $this->actingAs($user, 'web')->get('/api/user')->assertUnauthorized();
        $this->withBasicAuth($user->email, 'password')->get('/api/user')->assertUnauthorized();

        app(ClientRepository::class)->createPersonalAccessGrantClient('Profile API', 'users');
        $token = $user->createToken('Profile consumer', ['profile:read']);

        $this->withToken($token->accessToken)->getJson('/api/user')->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('email', $user->email)
            ->assertJsonMissingPath('monthly_pay')
            ->assertJsonMissingPath('app_authentication_secret')
            ->assertJsonMissingPath('password');
    }

    #[Test]
    public function an_mcp_token_cannot_read_the_api_profile(): void
    {
        $this->configurePassportKeys();
        Passport::actingAs(User::factory()->admin()->create(), ['mcp:use'], 'api');

        $this->getJson('/api/user')->assertForbidden();
    }

    private function configurePassportKeys(): void
    {
        $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($pair, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($pair)['key'],
        ]);
    }
}
