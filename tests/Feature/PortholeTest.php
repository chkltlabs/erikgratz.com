<?php

namespace Tests\Feature;

use App\Models\User;
use Chkltlabs\Porthole\Oauth\Server;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PortholeTest extends TestCase
{
    public function createApplication(): Application
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';

        $app->beforeBootstrapping(BootProviders::class, function (Application $app): void {
            $app['config']->set([
                'porthole.enabled' => true,
                'porthole.oauth.enabled' => true,
                'porthole.oauth.allow_non_local' => true,
            ]);
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function enabling_porthole_requires_oauth_and_the_site_owner(): void
    {
        $this->postJson('/mcp/porthole')->assertUnauthorized()->assertHeader('WWW-Authenticate');
        $this->getJson('/.well-known/oauth-protected-resource/mcp/porthole')->assertOk();
        $this->postJson('/porthole/oauth/register')->assertNotFound();

        $owner = User::where('email', 'erik@erikgratz.com')->sole();
        $otherAdmin = User::factory()->admin()->create();
        $this->assertTrue(Gate::forUser($owner)->allows('viewLogs'));
        $this->assertFalse(Gate::forUser($otherAdmin)->allows('viewLogs'));

        $server = app(Server::class);
        $redirect = 'http://127.0.0.1:49160/callback';
        $client = $server->registerPublicClient('Test client', [$redirect]);
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $request = $server->parseAuthorize([
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => $redirect,
            'state' => 'test-state', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
        $this->get('/porthole/oauth/authorize?'.http_build_query([
            ...$request, 'response_type' => 'code', 'code_challenge_method' => 'S256',
        ]))->assertRedirect(route('filament.admin.auth.login'));

        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
        $headers = ['Accept' => 'application/json, text/event-stream'];
        foreach ([$otherAdmin, $owner] as $user) {
            $token = $server->exchangeAuthorizationCode([
                'client_id' => $client['client_id'], 'redirect_uri' => $redirect, 'code_verifier' => $verifier,
                'code' => $server->issueCode($user->id, $request),
            ])['access_token'];
            $response = $this->postJson('/mcp/porthole', $message, $headers + ['Authorization' => 'Bearer '.$token]);
            if ($user->is($otherAdmin)) {
                $response->assertForbidden();

                continue;
            }

            $response->assertOk()
                ->assertJsonFragment(['name' => 'logs-search'])
                ->assertJsonMissing(['name' => 'logs-delete'])
                ->assertJsonMissing(['name' => 'horizon-pause'])
                ->assertJsonMissing(['name' => 'telescope-prune']);
        }
    }
}
