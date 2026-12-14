<?php

namespace Idaas\Passport;

//use Laravel\Passport\RouteRegistrar as LaravelRouteRegistrar;
use Illuminate\Contracts\Routing\Registrar as Router;

/**
 * @deprecated RouteRegister is removed at Passport 11.
 * See: https://github.com/laravel/passport/pull/1464
 * This implementation is preserved this way to document existing routes before this change.
 */
class RouteRegistrar
{
    /**
     * The router implementation.
     *
     * @var \Illuminate\Contracts\Routing\Registrar
     */
    protected $router;

    /**
     * Create a new route registrar instance.
     *
     * @param  \Illuminate\Contracts\Routing\Registrar  $router
     * @return void
     */
    public function __construct(Router $router)
    {
        $this->router = $router;
    }

    public function forAuthorization()
    {
        $this->router->group(['middleware' => ['web']], function ($router) {
            $router->get('/authorize', [
                'uses' => '\Idaas\Passport\Http\Controllers\AuthorizationController@authorize',
            ])->name('oauth.authorize');


            $router->get('/logout', [
                'uses' => '\Idaas\Passport\SessionManagementController@logout',
            ])->name('oidc.logout');
        });
    }

    public function forUserinfo()
    {
        $this->router->group([], function ($router) {
            $this->router->match(['get', 'post'], '/userinfo', [
                'uses' => '\Idaas\Passport\UserInfoController@userinfo',
            ])->name('oidc.userinfo');
        });
    }

    public function forIntrospect()
    {
        $middleware = config('openid.middleware', []);
        if (config('openid.introspection')) {
            $this->router->post('/introspect', [IntrospectionController::class, 'introspect'])
                ->middleware($middleware)->name('oauth.introspect');
        }
        if (config('openid.revocation')) {
            $this->router->post('/revoke', [RevokeController::class, 'index'])
                ->middleware($middleware)->name('oauth.revoke');
        }
    }

    public function forWellKnown()
    {
        $this->router->group([], function ($router) {
            $router->get('/.well-known/openid-configuration', [
                'uses' => '\Idaas\Passport\ProviderController@wellknown',
            ])->name('oidc.configuration');

            $router->get('/.well-known/jwks.json', [
                'uses' => '\Idaas\Passport\ProviderController@jwks',
            ])->name('oidc.jwks');

            $router->get('/.well-known/webfinger', [
                'uses' => '\Idaas\Passport\ProviderController@webfinger',
            ])->name('oidc.webfinger');
        });
    }

    public function forManagement()
    {
        $this->router->group(['middleware' => ['api']], function ($router) {
            $router->get('/oidc/provider', [
                'uses' => '\Idaas\Passport\ProviderController@index',
            ]);

            $router->put('/oidc/provider', [
                'uses' => '\Idaas\Passport\ProviderController@update',
            ]);
        });
    }

    public function forOIDCClients()
    {
        $this->router->group(['middleware' => ['api']], function ($router) {
            $router->get('/connect/register', [
                'uses' => '\Idaas\Passport\ClientController@forUser',
            ])->name('oidc.manage.client.list');

            $router->post('/connect/register', [
                'uses' => '\Idaas\Passport\ClientController@store',
            ])->name('oidc.manage.client.create');

            // Not in the specs, yet useful
            $router->get('/connect/register/{client_id}', [
                'uses' => '\Idaas\Passport\ClientController@get',
            ])->name('oidc.manage.client.get');

            $router->put('/connect/register/{client_id}', [
                'uses' => '\Idaas\Passport\ClientController@update',
            ])->name('oidc.manage.client.replace');

            $router->delete('/connect/register/{client_id}', [
                'uses' => '\Idaas\Passport\ClientController@destroy',
            ])->name('oidc.manage.client.delete');
        });
    }

    /**
     * Register the routes for retrieving and issuing access tokens.
     *
     * @return void
     */
    public function forAccessTokens()
    {
        $this->router->post('/token', [
            'uses' => '\Idaas\Passport\Http\Controllers\AccessTokenController@issueToken',
            'middleware' => 'throttle',
        ])->name('oauth.token');

        $this->router->group(['middleware' => ['web', 'auth']], function ($router) {
            $router->delete('/tokens/{token_id}', [
                'uses' => 'AuthorizedAccessTokenController@destroy',
            ]);
        });
    }

    public function all()
    {
        $this->forAuthorization();
        $this->forUserinfo();
        $this->forIntrospect();
        $this->forManagement();
        $this->forOIDCClients();
        $this->forAccessTokens();
    }
}
