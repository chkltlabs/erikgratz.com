<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PortholeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($pair, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($pair)['key'],
        ]);
    }

    public function createApplication(): Application
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';

        $app->beforeBootstrapping(BootProviders::class, function (Application $app): void {
            $app['config']->set('porthole.enabled', true);
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    #[Test]
    public function clients_can_discover_porthole_and_register_an_oauth_callback(): void
    {
        $this->postJson('/mcp/porthole')->assertUnauthorized()->assertHeader('WWW-Authenticate');
        $this->getJson('/.well-known/oauth-protected-resource/mcp/porthole')->assertOk()
            ->assertJsonPath('resource', url('/mcp/porthole'))
            ->assertJsonPath('authorization_servers.0', url('/'));
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('registration_endpoint', route('mcp.oauth.register'))
            ->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'))
            ->assertJsonPath('token_endpoint', route('passport.token'));
        $this->postJson('/porthole/oauth/register')->assertNotFound();

        $redirects = ['http://127.0.0.1:49160/callback', 'https://agent.example.test/oauth/callback'];
        $clientId = $this->postJson('/oauth/register', ['client_name' => 'Agent app', 'redirect_uris' => $redirects])
            ->assertCreated()
            ->assertJsonPath('redirect_uris', $redirects)
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonMissingPath('client_secret')
            ->json('client_id');
        $this->assertSame(['mcp:use'], Client::findOrFail($clientId)->scopes);

        $this->postJson('/oauth/register', ['redirect_uris' => ['http://agent.example.test/callback']])
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    #[Test]
    public function the_site_owner_can_consent_and_use_read_only_tools_with_a_passport_token(): void
    {
        $owner = User::where('email', 'erik@erikgratz.com')->sole();
        $otherAdmin = User::factory()->admin()->create();
        $this->assertTrue(Gate::forUser($owner)->allows('viewLogs'));
        $this->assertFalse(Gate::forUser($otherAdmin)->allows('viewLogs'));

        $redirect = 'http://127.0.0.1:49160/callback';
        $clientId = $this->postJson('/oauth/register', ['client_name' => 'Agent app', 'redirect_uris' => [$redirect]])
            ->assertCreated()->json('client_id');
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $authorization = route('passport.authorizations.authorize', [
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirect,
            'state' => 'test-state', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
        $this->get($authorization)->assertRedirect(route('filament.admin.auth.login'));
        $this->actingAs($otherAdmin, 'web')->get($authorization)->assertForbidden();
        $this->post('/oauth/authorize')->assertForbidden();
        $consent = $this->actingAs($owner, 'web')->get($authorization)
            ->assertOk()
            ->assertViewIs('auth.authorize')
            ->assertSee('Authorize Agent app')
            ->assertSee('Read site diagnostics through Porthole')
            ->assertSee($redirect);

        $denial = $this->submitConsent($consent, 'Deny access')->assertRedirect();
        $this->assertStringStartsWith($redirect.'?', $denial->headers->get('Location'));
        parse_str(parse_url($denial->headers->get('Location'), PHP_URL_QUERY), $deniedCallback);
        $this->assertSame('access_denied', $deniedCallback['error']);
        $this->assertSame('test-state', $deniedCallback['state']);
        $this->assertArrayNotHasKey('code', $deniedCallback);

        $approval = $this->submitConsent($this->get($authorization)->assertOk(), 'Authorize access')->assertRedirect();
        $this->assertStringStartsWith($redirect.'?', $approval->headers->get('Location'));
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $callback);
        $this->assertSame('test-state', $callback['state']);

        $token = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId,
            'redirect_uri' => $redirect, 'code_verifier' => $verifier, 'code' => $callback['code'],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('token_type', 'Bearer');
        $refreshed = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $token->json('refresh_token'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->withToken($refreshed->json('access_token'))->postJson('/mcp/porthole', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ])->assertOk()
            ->assertJsonFragment(['name' => 'logs-search'])
            ->assertJsonMissing(['name' => 'logs-delete'])
            ->assertJsonMissing(['name' => 'horizon-pause'])
            ->assertJsonMissing(['name' => 'telescope-prune']);
    }

    #[Test]
    public function a_passport_token_needs_the_mcp_scope_and_a_site_owner(): void
    {
        $owner = User::where('email', 'erik@erikgratz.com')->sole();
        $otherAdmin = User::factory()->admin()->create();
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        Passport::actingAs($owner, ['profile:read'], 'api');
        $this->postJson('/mcp/porthole', $message)->assertForbidden();

        Passport::actingAs($otherAdmin, ['mcp:use'], 'api');
        $this->postJson('/mcp/porthole', $message)->assertForbidden();
    }

    private function submitConsent(TestResponse $page, string $label): TestResponse
    {
        $document = new DOMDocument;
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query(sprintf('//form[button[normalize-space(.)="%s"]]', $label));
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertSame('post', $form->getAttribute('method'));

        $fields = [];
        foreach ($xpath->query('input[@type="hidden"]', $form) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $this->post($form->getAttribute('action'), $fields);
    }
}
