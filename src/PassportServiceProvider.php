<?php

namespace Idaas\Passport;

use DateInterval;
use Idaas\OpenID\Grant\AuthCodeGrant;
use Idaas\OpenID\Grant\ClaimTransferPolicyInterface;
use Idaas\OpenID\Grant\ImplicitGrant;
use Idaas\OpenID\Grant\RefreshTokenGrant;
use Idaas\OpenID\Repositories\ClaimRepositoryInterface;
use Idaas\OpenID\Repositories\UserRepositoryInterface;
use Idaas\OpenID\ResponseTypes\BearerTokenResponse;
use Idaas\OpenID\Session;
use Idaas\Passport\Bridge\AccessTokenRepository;
use Idaas\OpenID\Repositories\AccessTokenRepositoryInterface;
use Idaas\Passport\Bridge\ClaimRepository;
use Idaas\Passport\Bridge\UserRepository;
use Idaas\Passport\Guards\TokenGuard;
use Idaas\Passport\Http\Controllers\AuthorizationController;
use Idaas\Passport\Model\Client;
use Idaas\Passport\Model\PersonalAccessClient;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Bridge\AccessTokenRepository as BridgeAccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Bridge\ScopeRepository;
use Laravel\Passport\ClientRepository as PassportClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider as LaravelPassportServiceProvider;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use Illuminate\Auth\RequestGuard;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\PassportUserProvider;
use Laravel\Passport\TokenRepository;

class PassportServiceProvider extends LaravelPassportServiceProvider
{
    protected function getClientModel()
    {
        return Client::class;
    }

    protected function getPersonalAccessClientModel()
    {
        return PersonalAccessClient::class;
    }

    public function boot()
    {
        $this->publishes([__DIR__.'/../config/openid.php' => config_path('openid.php')], 'openid-config');
        Passport::useClientModel($this->getClientModel());
        Passport::usePersonalAccessClientModel($this->getPersonalAccessClientModel());
        parent::boot();

        // Passport 12 no longer calls registerMigrations(). Fresh installs
        // publish the OIDC tables independently of the optional claims column.
        if (!method_exists(LaravelPassportServiceProvider::class, 'registerMigrations')) {
            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'openid-migrations');
        }
        if ($this->app->runningInConsole()) {
            // Passport can redate its migrations at publish time. Keep a stable
            // filename that sorts after table creation even on migrate:fresh.
            $stamp = '2026_12_15_000001';
            foreach (glob(database_path('migrations/*_create_oauth_access_tokens_table.php')) as $file) {
                $stamp = max($stamp, substr(basename($file), 0, 17));
            }
            $this->publishes([
                __DIR__.'/../database/optional/extend_passport_access_tokens_with_claims.php'
                    => database_path("migrations/{$stamp}_extend_passport_access_tokens_with_claims.php"),
            ], 'openid-claims-migrations');
        }

        $this->app->bindIf(ClaimRepositoryInterface::class, ClaimRepository::class);
        $this->app->bindIf(UserRepositoryInterface::class, UserRepository::class);

        $this->app->scopedIf(AccessTokenRepositoryInterface::class, AccessTokenRepository::class);
        $this->app->bindIf(BridgeAccessTokenRepository::class, AccessTokenRepositoryInterface::class);

        $this->publishes(
            [
                __DIR__ . '/../examples/App/User.php' => app_path('User.php'),
                __DIR__ . '/../examples/App/Providers/AuthServiceProvider.php' =>
                app_path('Providers/AuthServiceProvider.php'),
                __DIR__ . '/../examples/config/auth.php' =>
                config_path('auth.php'),
            ]
        );
    }

    protected function makeCryptKey($type)
    {
        if ($type == 'private') {
            return KeyRepository::identified(resolve(SigningKeys::class)->getPrivateKey());
        } else {
            return resolve(SigningKeys::class)->getPublicKey();
        }
    }

    protected function registerAuthorizationServer()
    {
        parent::registerAuthorizationServer();
        // Keep Passport's grant configuration but never retain a tenant's signing key across requests.
        $factory = $this->app->getBindings()[AuthorizationServer::class]['concrete'];
        $this->app->scoped(AuthorizationServer::class, $factory);
    }

    protected function registerResourceServer()
    {
        $this->app->scoped(ResourceServer::class, function () {
            return new ResourceServer(
                $this->app->make(AccessTokenRepositoryInterface::class),
                $this->makeCryptKey('public')
            );
        });
    }

    public function makeAuthorizationServer()
    {
        $server = new AuthorizationServer(
            $this->app->make(Bridge\ClientRepository::class),
            $this->app->make(AccessTokenRepositoryInterface::class),
            $this->app->make(ScopeRepository::class),
            $this->makeCryptKey('private'),
            app('encrypter')->getKey(),
            new BearerTokenResponse
        );

        $authCodeGrant = new AuthCodeGrant(
            $this->app->make(AuthCodeRepository::class),
            $this->app->make(RefreshTokenRepository::class),
            $this->app->make(ClaimRepositoryInterface::class),
            $this->app->make(Session::class),
            new DateInterval('PT10M'),
            new DateInterval('PT10M')
        );
        $authCodeGrant->setIssuer(url('/'));

        $authCodeGrant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
        $server->enableGrantType($authCodeGrant, Passport::tokensExpireIn());

        $server->enableGrantType(
            new ImplicitGrant(
                $this->app->make(UserRepositoryInterface::class),
                $this->app->make(ClaimRepositoryInterface::class),
                $this->app->make(Session::class),
                new DateInterval('PT10M'),
                new DateInterval('PT10M')
            )
        );

        return $server;
    }

    /**
     * Register the client repository.
     *
     * @return void
     */
    protected function registerClientRepository()
    {
        $this->app->singleton(PassportClientRepository::class, function ($container) {
            $config = $container->make('config')->get('passport.personal_access_client');

            return new ClientRepository($config['id'] ?? null, $config['secret'] ?? null);
        });
    }

    protected function makeRefreshTokenGrant()
    {
        if (!config('openid.preserve_claims_on_refresh', true)) {
            return parent::makeRefreshTokenGrant();
        }

        $grant = new RefreshTokenGrant(
            $this->app->make(RefreshTokenRepository::class),
            $this->app->make(ClaimRepositoryInterface::class),
            $this->app->bound(ClaimTransferPolicyInterface::class)
                ? $this->app->make(ClaimTransferPolicyInterface::class)
                : null
        );
        $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());

        return $grant;
    }

    protected function makeGuard(array $config)
    {
        return new RequestGuard(function ($request) use ($config) {
            return (new TokenGuard(
                $this->app->make(ResourceServer::class),
                new PassportUserProvider(Auth::createUserProvider($config['provider']), 'users'),
                $this->app->make(TokenRepository::class),
                $this->app->make(ClientRepository::class),
                $this->app->make('encrypter'),
                $this->app['request'],
            ))->user();
        }, $this->app['request']);
    }

    protected function registerMigrations()
    {
        parent::registerMigrations();

        if (Passport::$runsMigrations) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }
    }

    protected function registerRoutes()
    {
        parent::registerRoutes();

        if (Passport::$registersRoutes) {
            Route::group([
                'namespace' => 'Laravel\Passport\Http\Controllers',
            ], function () {
                $this->loadRoutesFrom(__DIR__ . '/../src/routes/web.php');
            });
        }
    }

    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../config/openid.php', 'openid');
        $this->app->bindIf(SigningKeys::class, KeyRepository::class);
        $this->app->bindIf(Tokens\ClientAuthenticator::class, Tokens\ClientSecrets::class);
        $this->app->bindIf(Tokens\TokenPolicy::class, Tokens\OwnerPolicy::class);
        $this->app->bindIf(Tokens\TokenInspector::class, Tokens\PassportTokens::class);
        parent::register();
        $this->app->when(AuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(fn() => Auth::guard(config('passport.guard', null)));
    }
}
