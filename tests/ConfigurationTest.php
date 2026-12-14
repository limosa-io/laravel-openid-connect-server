<?php

namespace IdaasPassportTests;

use Idaas\OpenID\CryptKey;
use Idaas\Passport\KeyRepository;
use Idaas\Passport\SigningKeys;
use Idaas\Passport\Tokens\ClientAuthenticator;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;

class ConfigurationTest extends PackageTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set([
            'passport.path' => 'identity',
            'openid.revocation' => false,
            'openid.auth_methods' => ['client_secret_basic', 'unknown'],
            'openid.key_id' => 'configured',
        ]);
    }

    public function testDiscoveryMatchesEnabledRoutesAndConfiguredMethods(): void
    {
        $this->assertFalse(app('router')->has('oauth.revoke'));
        $this->assertSame('/identity/introspect', route('oauth.introspect', [], false));
        $metadata = $this->get('/.well-known/openid-configuration')->assertOk()->json();
        $this->assertSame(route('oauth.introspect'), $metadata['introspection_endpoint']);
        $this->assertSame(['client_secret_basic'], $metadata['introspection_endpoint_auth_methods_supported']);
        $this->assertArrayNotHasKey('revocation_endpoint', $metadata);
        $this->get('/.well-known/jwks.json')->assertOk()->assertJsonPath('keys.0.kid', 'configured');
        $this->assertSame('configured', app(SigningKeys::class)->getPrivateKey()->getKid());
    }

    public function testConfigurationSurvivesLaravelCacheFormat(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'openid');
        try {
            $settings = config('openid');
            file_put_contents($path, '<?php return '.var_export($settings, true).';');
            config(['openid' => require $path]);
            $this->assertSame($settings, config('openid'));
            $this->assertSame('configured', app(SigningKeys::class)->getPrivateKey()->getKid());
            $this->assertFalse(config('openid.revocation'));
        } finally {
            unlink($path);
        }
    }

    public function testCustomAuthenticator(): void
    {
        app()->instance(ClientAuthenticator::class, new class implements ClientAuthenticator {
            public function methods(): array
            {
                return ['test'];
            }

            public function authenticate(Request $request): ?Client
            {
                return $request->header('X-Test') === 'yes' ? new Client() : null;
            }
        });
        $this->get('/.well-known/openid-configuration')->assertOk()
            ->assertJsonPath('introspection_endpoint_auth_methods_supported', ['test']);
        $this->post('/identity/introspect', ['token' => 'invalid'])->assertStatus(401);
        $this->post('/identity/introspect', ['token' => 'invalid'], ['X-Test' => 'yes'])
            ->assertExactJson(['active' => false]);
    }

    public function testTenantKeySelectionAndRotation(): void
    {
        $first = app(AuthorizationServer::class);
        $resource = app(ResourceServer::class);
        $old = app(SigningKeys::class)->getPublicKey();
        $pair = KeyRepository::generateNew();
        app()->forgetScopedInstances();
        app()->instance(KeyRepository::class, new class($pair, $old) extends KeyRepository {
            public function __construct(private array $pair, private CryptKey $old)
            {
            }

            public function getPrivateKey(): CryptKey
            {
                return (new CryptKey($this->pair['private_key']))->setKid('tenant');
            }

            public function getPublicKey(): CryptKey
            {
                return (new CryptKey($this->pair['public_key']))->setKid('tenant')->setX509($this->pair['x509']);
            }

            public function getAllPublicKeys()
            {
                return [$this->getPublicKey(), $this->old];
            }
        });

        $this->assertNotSame($first, app(AuthorizationServer::class));
        $this->assertNotSame($resource, app(ResourceServer::class));
        $keys = $this->get('/.well-known/jwks.json')->assertOk()->json('keys');
        $this->assertSame(['tenant', 'configured'], array_column($keys, 'kid'));
        $this->assertNotSame($keys[0]['n'], $keys[1]['n']);
        $this->assertSame('tenant', app(SigningKeys::class)->getPrivateKey()->getKid());
    }
}
