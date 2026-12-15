<?php

namespace IdaasPassportTests;

use DateInterval;
use Idaas\OpenID\Entities\ClaimEntityInterface;
use Idaas\OpenID\Grant\ClaimTransferPolicyInterface;
use Idaas\OpenID\Repositories\AccessTokenRepositoryInterface;
use Idaas\OpenID\Repositories\ClaimRepositoryInterface;
use Idaas\OpenID\Repositories\UserRepositoryInterface;
use Idaas\Passport\Bridge\ClaimEntity;
use Idaas\Passport\Bridge\ClaimRepository;
use Idaas\Passport\Bridge\UserRepository;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\User;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;

class RefreshClaimsTest extends PackageTestCase
{
    private const REDIRECT = 'https://client.test/callback';
    private const CLAIMS = [
        'userinfo' => ['nickname' => ['essential' => true], 'email' => null],
        'id_token' => ['given_name' => null],
    ];

    private array $credentials;
    private DateInterval $accessTtl;
    private DateInterval $refreshTtl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accessTtl = Passport::tokensExpireIn();
        $this->refreshTtl = Passport::refreshTokensExpireIn();
        Passport::tokensExpireIn(new DateInterval('PT17M'));
        Passport::refreshTokensExpireIn(new DateInterval('P3D'));
        Passport::tokensCan(['openid' => 'OpenID', 'email' => 'Email']);

        $client = app(ClientRepository::class)->create(1, 'Client', self::REDIRECT);
        $client->grant_types = ['authorization_code', 'refresh_token'];
        $client->save();
        $this->credentials = ['client_id' => $client->getKey(), 'client_secret' => $client->secret];
    }

    protected function tearDown(): void
    {
        Passport::tokensExpireIn($this->accessTtl);
        Passport::refreshTokensExpireIn($this->refreshTtl);
        Passport::useTokenModel(Token::class);
        parent::tearDown();
    }

    private function migration()
    {
        $paths = ServiceProvider::pathsToPublish(null, 'openid-claims-migrations');
        self::assertCount(1, $paths);
        return require glob(array_key_first($paths).'/*.php')[0];
    }

    private function authorize(array $claims = self::CLAIMS): array
    {
        $server = app(AuthorizationServer::class);
        $query = [
            'client_id' => $this->credentials['client_id'],
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => 'openid email',
        ];
        if ($claims) {
            $query['claims'] = json_encode($claims);
        }
        $authorization = $server->validateAuthorizationRequest(
            (new ServerRequest('GET', '/oauth/authorize'))->withQueryParams($query)
        );
        $authorization->setUser(new User('42'));
        $authorization->setAuthorizationApproved(true);
        $response = $server->completeAuthorizationRequest($authorization, new Response());
        parse_str(parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $params);

        return $this->exchange([
            'grant_type' => 'authorization_code', 'code' => $params['code'], 'redirect_uri' => self::REDIRECT,
        ]);
    }

    private function refresh(array $tokens, ?string $scope = null): array
    {
        return $this->exchange(array_filter([
            'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'scope' => $scope,
        ]));
    }

    private function exchange(array $params): array
    {
        $request = (new ServerRequest('POST', '/oauth/token'))->withParsedBody($params + $this->credentials);
        $response = app(AuthorizationServer::class)->respondToAccessTokenRequest($request, new Response());
        $tokens = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $validated = app(ResourceServer::class)->validateAuthenticatedRequest(
            (new ServerRequest('GET', '/oauth/userinfo'))->withHeader('Authorization', 'Bearer '.$tokens['access_token'])
        );
        $tokens['id'] = $validated->getAttribute('oauth_access_token_id');
        self::assertEqualsWithDelta(17 * 60, $tokens['expires_in'], 5);
        $expiry = Passport::refreshToken()->where('access_token_id', $tokens['id'])->firstOrFail()->expires_at;
        self::assertEqualsWithDelta(time() + 3 * 86400, $expiry->getTimestamp(), 10);

        return $tokens;
    }

    private function claims(array $tokens): array
    {
        $token = app(AccessTokenRepositoryInterface::class)->getAccessToken($tokens['id']);
        $claims = [];
        foreach ($token->getClaims() as $claim) {
            $claims[$claim->getIdentifier()] = $claim->getEssential();
        }

        return $claims;
    }

    public function testClaimsSurviveRotationAndUserInfoHonorsNarrowerScopes(): void
    {
        $this->migration()->up();
        $this->app->bind(UserRepositoryInterface::class, ClaimsUserRepository::class);

        $initial = $this->authorize();
        self::assertArrayHasKey('id_token', $initial);
        self::assertSame(['given_name' => false, 'nickname' => true, 'email' => false], $this->claims($initial));
        $first = $this->refresh($initial);
        self::assertNotSame($initial['refresh_token'], $first['refresh_token']);
        self::assertTrue(Passport::token()->find($initial['id'])->revoked);
        self::assertSame(['nickname' => true, 'email' => false], $this->claims($first));

        $second = $this->refresh($first, 'openid');
        self::assertSame(['nickname' => true], $this->claims($second));
        $third = $this->refresh($second);
        $this->get('/oauth/userinfo', ['Authorization' => 'Bearer '.$third['access_token']])
            ->assertOk()->assertExactJson(['sub' => '42', 'names' => ['nickname']]);

        $this->expectException(OAuthServerException::class);
        $this->refresh($first);
    }

    public function testOrdinaryRefreshDoesNotRequireTheOptionalColumn(): void
    {
        self::assertFalse(Schema::hasColumn('oauth_access_tokens', 'claims'));
        self::assertSame([], $this->claims($this->refresh($this->authorize([]))));
    }

    public function testExpiredAccessTokenStillHasClaimsForRefresh(): void
    {
        $this->migration()->up();
        $initial = $this->authorize();
        Passport::token()->find($initial['id'])->update(['expires_at' => now()->subMinute()]);
        self::assertSame(['nickname' => true, 'email' => false], $this->claims($this->refresh($initial)));
    }

    public function testDisablingTransferUsesPassportRefresh(): void
    {
        config(['openid.preserve_claims_on_refresh' => false]);
        $this->migration()->up();
        $initial = $this->authorize();
        self::assertNotEmpty($this->claims($initial));
        self::assertSame([], $this->claims($this->refresh($initial)));
    }

    public function testScopedPolicyAndClaimRepositoryAreResolvedForEachTenant(): void
    {
        $this->migration()->up();
        $this->app->scoped(ClaimRepositoryInterface::class, function () {
            return new class extends ClaimRepository {
                public function getClaimEntityByIdentifier($identifier, $type, $essential)
                {
                    if ($identifier === 'email') {
                        return null;
                    }
                    return new class($identifier, $type, $essential) extends ClaimEntity {
                        public function jsonSerialize(): array
                        {
                            return [
                                'id' => $this->getIdentifier(),
                                'type' => $this->getType(),
                                'essential' => $this->getEssential(),
                            ];
                        }
                    };
                }
            };
        });
        $this->app->scoped(ClaimTransferPolicyInterface::class, function () {
            return new class(config('tenant')) implements ClaimTransferPolicyInterface {
                public function __construct(private string $tenant)
                {
                }

                public function allows(ClaimEntityInterface $claim, AccessTokenEntityInterface $token): bool
                {
                    return $claim->getIdentifier() === $this->tenant;
                }
            };
        });

        foreach (['alpha', 'beta'] as $tenant) {
            config(['tenant' => $tenant]);
            $this->app->forgetScopedInstances();
            $initial = $this->authorize(['userinfo' => ['alpha' => null, 'beta' => null, 'email' => null]]);
            self::assertSame(['alpha' => false, 'beta' => false], $this->claims($initial));
            self::assertSame([$tenant => false], $this->claims($this->refresh($initial)));
        }
    }

    public function testCustomModelAndExistingStorageSurviveMigrationAndRollback(): void
    {
        Passport::useTokenModel(CastToken::class);
        Schema::table('oauth_access_tokens', fn ($table) => $table->text('claims')->nullable());
        $initial = $this->authorize();
        $before = Passport::token()->find($initial['id'])->claims;
        self::assertIsArray($before);
        $this->migration()->up();
        $this->migration()->down();
        self::assertSame($before, Passport::token()->find($initial['id'])->claims);
        self::assertSame(['nickname' => true, 'email' => false], $this->claims($this->refresh($initial)));
    }
}

class CastToken extends Token
{
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->mergeCasts(['claims' => 'array']);
    }
}

class ClaimsUserRepository extends UserRepository
{
    public function getUserByIdentifier($identifier): ?UserEntityInterface
    {
        return new User($identifier);
    }

    public function getAttributes(UserEntityInterface $user, $claims, $scopes)
    {
        return ['sub' => $user->getIdentifier(), 'names' => array_map(fn ($c) => $c->getIdentifier(), $claims)];
    }
}
