<?php

namespace IdaasPassportTests;

use DateTimeImmutable;
use Idaas\Passport\KeyRepository;
use Idaas\Passport\Tokens\InspectedToken;
use Idaas\Passport\Tokens\OwnerPolicy;
use Idaas\Passport\Tokens\TokenPolicy;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Bridge\AccessToken;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\RefreshToken;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Idaas\Passport\Tokens\TokenRevoked;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;

class TokenEndpointsTest extends PackageTestCase
{
    private Client $owner;
    private array $credentials;
    private string $access;
    private string $refresh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = app(ClientRepository::class)->create(1, 'Owner', 'https://example.test');
        $this->credentials = ['client_id' => $this->owner->getKey(), 'client_secret' => $this->owner->secret];
        $this->issue();
    }

    private function issue(string $expires = '+1 hour'): void
    {
        $client = new BridgeClient($this->owner->getKey(), 'Owner', 'https://example.test', true);
        $access = new AccessToken('1', [new Scope('openid')], $client);
        $access->setPrivateKey(app(KeyRepository::class)->getPrivateKey());
        $access->setIdentifier(bin2hex(random_bytes(32)));
        $access->setExpiryDateTime(new DateTimeImmutable($expires));
        app(AccessTokenRepository::class)->persistNewAccessToken($access);
        $refresh = new RefreshToken();
        $refresh->setIdentifier(bin2hex(random_bytes(32)));
        $refresh->setAccessToken($access);
        $refresh->setExpiryDateTime(new DateTimeImmutable('+1 day'));
        app(RefreshTokenRepository::class)->persistNewRefreshToken($refresh);

        $response = new BearerTokenResponse();
        $response->setAccessToken($access);
        $response->setRefreshToken($refresh);
        $response->setEncryptionKey(app('encrypter')->getKey());
        $body = json_decode((string) $response->generateHttpResponse(new Response())->getBody(), true);
        $this->access = $body['access_token'];
        $this->refresh = $body['refresh_token'];
    }

    private function inspect(string $value)
    {
        return $this->post('/oauth/introspect', ['token' => $value] + $this->credentials)->assertOk();
    }

    private function revoke(string $value): void
    {
        $this->post('/oauth/revoke', ['token' => $value] + $this->credentials)->assertOk()->assertContent('');
    }

    public function testAccessLifecycle(): void
    {
        $count = 0;
        Event::listen(TokenRevoked::class, function () use (&$count) {
            $count++;
        });
        $this->inspect($this->access)->assertJson([
            'active' => true, 'scope' => 'openid', 'client_id' => $this->owner->getKey(),
            'sub' => '1', 'token_type' => 'access_token',
        ])->assertJsonStructure(['exp', 'iat', 'nbf', 'jti']);
        $this->revoke($this->access);
        $this->revoke($this->access);
        $this->assertSame(1, $count);
        $this->inspect($this->access)->assertExactJson(['active' => false]);
        $this->inspect($this->refresh)->assertJson(['active' => true]);
        $this->expectException(OAuthServerException::class);
        app(ResourceServer::class)->validateAuthenticatedRequest(
            new ServerRequest('GET', '/', ['Authorization' => 'Bearer '.$this->access])
        );
    }

    public function testRefreshLifecycleAndHints(): void
    {
        $header = ['Authorization' => 'Basic '.base64_encode(implode(':', $this->credentials))];
        $this->post('/oauth/introspect', [
            'token' => $this->refresh, 'token_type_hint' => 'access_token',
        ], $header)->assertOk()->assertJson(['active' => true, 'token_type' => 'refresh_token']);
        $this->post('/oauth/revoke', [
            'token' => $this->refresh, 'token_type_hint' => 'refresh_token',
        ], $header)->assertOk();
        $this->inspect($this->refresh)->assertExactJson(['active' => false]);
        $this->inspect($this->access)->assertExactJson(['active' => false]);
    }

    public function testCascadeOptions(): void
    {
        config(['openid.revoke_access_with_refresh' => false, 'openid.revoke_refresh_with_access' => true]);
        $this->revoke($this->refresh);
        $this->inspect($this->access)->assertJson(['active' => true]);
        $this->issue();
        $this->revoke($this->access);
        $this->inspect($this->refresh)->assertExactJson(['active' => false]);
    }

    public function testInvalidAndExpiredTokens(): void
    {
        foreach (['bad', 'x.y.z', substr($this->access, 0, -6).'broken', substr($this->refresh, 4)] as $value) {
            $this->inspect($value)->assertExactJson(['active' => false]);
            $this->revoke($value);
        }
        $this->issue('-1 hour');
        $this->inspect($this->access)->assertExactJson(['active' => false]);
        $this->inspect($this->refresh)->assertJson(['active' => true]);
        Passport::refreshToken()->newQuery()->update(['expires_at' => now()->subMinute()]);
        $this->inspect($this->refresh)->assertExactJson(['active' => false]);
    }

    public function testAuthenticationAndDisabledTypes(): void
    {
        foreach (['introspect', 'revoke'] as $path) {
            $this->post('/oauth/'.$path, ['token' => $this->access])->assertStatus(401);
            $this->post('/oauth/'.$path, $this->credentials)->assertStatus(400);
            $this->post('/oauth/'.$path, ['token' => $this->access, 'client_secret' => 'wrong']
                + $this->credentials)->assertStatus(401);
        }
        $this->assertArrayNotHasKey('secret', $this->owner->toArray());
        config(['openid.token_types' => ['access_token']]);
        $this->inspect($this->refresh)->assertExactJson(['active' => false]);
        $this->post('/oauth/revoke', ['token' => $this->refresh] + $this->credentials)
            ->assertStatus(400)->assertJson(['error' => 'unsupported_token_type']);
        $this->owner->forceFill(['public' => 'public'])->save();
        $this->post('/oauth/introspect', ['token' => $this->access] + $this->credentials)->assertStatus(401);
    }

    public function testHashedSecretsAndAccessHint(): void
    {
        Passport::$hashesClientSecrets = true;
        try {
            $this->owner->secret = 'client-password';
            $this->owner->save();
            $this->credentials['client_secret'] = 'client-password';
            $this->inspect($this->access)->assertJson(['active' => true]);
            $this->post('/oauth/revoke', [
                'token' => $this->access, 'token_type_hint' => 'access_token',
            ] + $this->credentials)->assertOk();
            $this->inspect($this->access)->assertExactJson(['active' => false]);
        } finally {
            Passport::$hashesClientSecrets = false;
        }
    }

    public function testTrustedResourceServerCanOnlyInspect(): void
    {
        $other = app(ClientRepository::class)->create(2, 'Other', 'https://other.test');
        $this->credentials = ['client_id' => $other->getKey(), 'client_secret' => $other->secret];
        foreach ([$this->access, $this->refresh] as $token) {
            $this->inspect($token)->assertExactJson(['active' => false]);
            $this->revoke($token);
        }

        app()->instance(TokenPolicy::class, new class extends OwnerPolicy {
            public function canIntrospect(Client $client, InspectedToken $token): bool
            {
                return $client->name === 'Other';
            }

            public function additionalClaims(Client $client, InspectedToken $token): array
            {
                return ['active' => false, 'extra' => 'allowed'];
            }
        });
        $this->revoke($this->access);
        foreach ([$this->access, $this->refresh] as $token) {
            $this->inspect($token)->assertJson(['active' => true, 'extra' => 'allowed']);
        }
    }
}
