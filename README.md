# Laravel OpenID Connect Server

[![CI](https://github.com/limosa-io/laravel-openid-connect-server/actions/workflows/ci.yml/badge.svg)](https://github.com/limosa-io/laravel-openid-connect-server/actions/workflows/ci.yml)
[![Latest version](https://poser.pugx.org/nl.idaas/laravel-openid-connect/v/stable)](https://packagist.org/packages/nl.idaas/laravel-openid-connect)

This package adds OpenID Connect to Laravel Passport. Use a supported Laravel release and serve all endpoints over HTTPS.

## Install or upgrade to v0.7.0

```sh
composer require nl.idaas/laravel-openid-connect:^0.7
php artisan vendor:publish --tag=openid-config
```

The configuration file is optional. New installations need Passport signing keys, UUID client IDs, Passport migrations and the package's OIDC migrations. Follow the Passport installation instructions for your installed major version. Keep keys outside source control. For an existing installation, keep the current keys and application encryption key.

For a **fresh Passport 12 application**, publish the OIDC tables first. Run the following commands with a configured database. Let Passport run its migrations and decline the sample clients if you do not need them.

```sh
php artisan vendor:publish --tag=openid-migrations
php artisan passport:install --uuids
php artisan migrate
```

Passport 11 loads the OIDC migrations automatically by default. Skip these installation steps on an existing system.

### Requested claims and refresh tokens

The default provider now preserves explicit UserInfo claims and their `essential` flags when a client refreshes a token. The client's `grant_types` must include `refresh_token`. Existing clients keep their permissions. Check your Passport access and refresh token lifetimes before upgrading. They now apply to the initial OpenID code exchange as well as refreshes.

If you accept the OIDC `claims` parameter and use default storage, publish and run the optional migration **after Passport has created its tables** and before accepting requests.

```sh
php artisan vendor:publish --tag=openid-claims-migrations
php artisan migrate
```

The migration adds a nullable JSON `claims` column to the configured Passport token model's table, normally `oauth_access_tokens`. It uses that model's connection. Existing columns and data are left intact. Rollback deliberately keeps the column because ownership cannot be inferred. You can skip the migration if you already store claims, supply your own access token repository, or use only scope-based claims. Keep access token records until their refresh tokens expire.

Set `'preserve_claims_on_refresh' => false` in `config/openid.php` to use Passport's original refresh grant. This setting does not disable storage during authorization. Existing published configs inherit the new default without republishing.

Removing `openid` drops all explicit claims. Removing a scope drops explicit claims mapped only to that scope. Independent requests survive. The refresh grant ignores new claim requests and excludes ID-token-only claims. To further restrict transfers, implement `ClaimTransferPolicyInterface` and bind it in your service provider's `register()` method.

```php
use Idaas\OpenID\Grant\ClaimTransferPolicyInterface;
use Idaas\OpenID\Repositories\ClaimRepositoryInterface;

$this->app->scoped(ClaimTransferPolicyInterface::class, TenantClaimPolicy::class);
$this->app->scoped(ClaimRepositoryInterface::class, TenantClaimRepository::class);
```

The policy receives each eligible claim and the new access token in `allows($claim, $token): bool`. Both bindings are optional. A custom claim repository maps scopes via `getClaimsByScope()` and reconstructs stored claims via `getClaimEntityByIdentifier()`. Return null to omit an unsupported claim. Serialize claim objects with `identifier`, `type` and `essential`. The bridge also reads legacy `id` keys, raw JSON and Laravel array casts. Bind `Idaas\OpenID\Repositories\AccessTokenRepositoryInterface` for alternative storage. Resolve the tenant before resolving these services.

### Upgrading from v0.5.0

When upgrading from v0.5.0, update clients to authenticate at the token management endpoints. The default signing key ID is now the string `"1"`. Refresh cached discovery metadata and JWKS. Client lists and client detail responses omit secrets. Capture new credentials when creating a client. Rebuild any Laravel config and route caches after changing settings and restart long-lived workers.

## Inspect and revoke tokens

Read `/.well-known/openid-configuration` for the actual URLs. The default prefix is `oauth`, configurable through `passport.path`. Use a confidential client's credentials with HTTP Basic or form fields named `client_id` and `client_secret`. Use one method per request and keep credentials and tokens out of URLs and logs.

```sh
curl -u "$CLIENT_ID:$CLIENT_SECRET" --data-urlencode "token=$ACCESS_TOKEN" \
  "$ISSUER/oauth/introspect"

curl -u "$CLIENT_ID:$CLIENT_SECRET" --data-urlencode "token=$REFRESH_TOKEN" \
  -d token_type_hint=refresh_token "$ISSUER/oauth/revoke"
```

An example active response is shown below. Available claims depend on the token.

```json
{"active":true,"client_id":"example-client","token_type":"access_token","scope":"openid","sub":"42","exp":1893456000}
```

Invalid, expired, revoked or unauthorized tokens return `{"active":false}` on introspection. Revocation returns an empty HTTP 200 for success, a repeat request or an unknown or inaccessible token. Missing credentials or invalid authentication return 401. A missing token returns 400. The optional hint never determines ownership or token validity.

## Settings

Publish [config/openid.php](config/openid.php) to override these defaults.

| Setting | Default | Effect |
| --- | --- | --- |
| `introspection`, `revocation` | both true | Disable either to remove its route and discovery entry. |
| `preserve_claims_on_refresh` | true | Transfer eligible explicit UserInfo claims when refreshing. |
| `middleware` | `['throttle:60,1']` | Middleware on both routes. Retain rate limiting when adding tenant resolution. |
| `auth_methods` | `client_secret_basic`, `client_secret_post` | Array of allowed methods for the default authenticator. |
| `token_types` | `access_token`, `refresh_token` | Array of accepted token types. Disabling refresh revocation limits RFC 7009 support. |
| `revoke_access_with_refresh` | true | Revoke the access token linked to the submitted refresh token. |
| `revoke_refresh_with_access` | false | Set to true to revoke linked refresh tokens too. Otherwise the client can still refresh. |
| `key_id` | `'1'` | Fallback ID for a key without its own ID. |

## Application policies

By default, only the issuing client can inspect or revoke its tokens. To authorize a trusted resource server for specific access tokens, extend the policy and bind it in your service provider's `register()` method. Keep the allowlist specific to the current tenant and API. This example leaves revocation owner-only.

```php
use Idaas\Passport\Tokens\InspectedToken;
use Idaas\Passport\Tokens\OwnerPolicy;
use Idaas\Passport\Tokens\TokenPolicy;
use Laravel\Passport\Client;

class OrdersPolicy extends OwnerPolicy
{
    public function canIntrospect(Client $client, InspectedToken $token): bool
    {
        return parent::canIntrospect($client, $token)
            || ($token->type() === 'access_token'
                && (string) $client->getKey() === config('services.orders.client_id')
                && in_array('orders.read', explode(' ', $token->claims['scope'] ?? ''), true));
    }
}

// In register()
$this->app->bind(TokenPolicy::class, OrdersPolicy::class);
```

Override `additionalClaims()` to append claims after authorization. Standard response fields take precedence. Override `canRevoke()` separately only if the application explicitly delegates revocation.

For another client authentication scheme implement [ClientAuthenticator](src/Tokens/ClientAuthenticator.php). For example, an application using mutual TLS can bind its certificate verifier as follows.

```php
$this->app->scoped(\Idaas\Passport\Tokens\ClientAuthenticator::class, VerifiedCertificateClients::class);
```

Return an active Passport client only after verifying its credentials. Return null on failure. The `methods()` result is published in discovery and must match the methods the implementation accepts. Never trust a client-supplied certificate header.

Bind [TokenInspector](src/Tokens/TokenInspector.php) for another token format or storage system. Validate tokens before returning an `InspectedToken`. Default Passport revocation dispatches [TokenRevoked](src/Tokens/TokenRevoked.php) after commit. Listen for this event to clear application caches using the tenant and affected token IDs.

## Tenant keys and rotation

Bind [SigningKeys](src/SigningKeys.php) in your service provider or keep an existing `KeyRepository` binding.

```php
$this->app->scoped(\Idaas\Passport\SigningKeys::class, TenantSigningKeys::class);
```

Resolve the tenant from trusted application context before resolving OAuth services, including discovery and JWKS requests. Scope client and token storage to that tenant too. Use one tenant per Laravel request scope and clear scoped instances between jobs.

Return the active signing pair from `getPrivateKey()` and `getPublicKey()`. Set the same unique string ID on both with `CryptKey::setKid()`. Return only public keys from `getAllPublicKeys()`. During rotation, publish the next public key before switching signers and retain previous public keys until outstanding ID tokens and downstream caches expire. The built-in Passport resource server validates access tokens with the active public key. Configure a separate validator if older access tokens must survive rotation.

## Tests

Run `composer install` and `vendor/bin/phpunit`. Tests use in-memory SQLite and fixture keys exclusively for testing.

## License

[LGPL-3.0-only](LICENSE.md)
