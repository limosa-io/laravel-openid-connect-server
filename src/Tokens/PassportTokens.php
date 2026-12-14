<?php

namespace Idaas\Passport\Tokens;

use Illuminate\Contracts\Encryption\Encrypter;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshTokenRepository;
use Laravel\Passport\TokenRepository;
use Lcobucci\JWT\Parser;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Nyholm\Psr7\ServerRequest;

class PassportTokens implements TokenInspector
{
    use CryptTrait;

    public function __construct(
        private TokenRepository $tokens,
        private RefreshTokenRepository $refresh,
        private AccessTokenRepository $bridge,
        private ClientRepository $clients,
        private Parser $parser,
        private Encrypter $encrypter,
    ) {
    }

    public function inspect(string $token, ?string $hint): ?InspectedToken
    {
        // Passport's encrypted refresh tokens and compact JWTs are disjoint.
        // An incorrect hint must not prevent finding the actual token.
        if (ctype_xdigit($token) && strlen($token) % 2 === 0) {
            return $this->refreshToken($token);
        }
        if (!preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/D', $token)) {
            return null;
        }

        $request = new ServerRequest('POST', '/', ['Authorization' => 'Bearer '.$token]);
        try {
            $validated = resolve(ResourceServer::class)->validateAuthenticatedRequest($request);
        } catch (OAuthServerException $e) {
            return null;
        }
        $id = $validated->getAttribute('oauth_access_token_id');
        $client = $validated->getAttribute('oauth_client_id');
        if (!is_string($id) || !is_string($client)) {
            return null;
        }
        $row = $this->tokens->find($id);
        if (!$row || $row->revoked || $row->expires_at?->isPast()
            || (string) $row->client_id !== $client || !$this->clients->findActive($client)) {
            return null;
        }

        $claims = $this->parser->parse($token)->claims();
        $data = [
            'jti' => $id,
            'aud' => $client,
            'scope' => implode(' ', $validated->getAttribute('oauth_scopes') ?? []),
        ];
        foreach (['iat', 'exp', 'nbf'] as $name) {
            if ($claims->has($name)) {
                $data[$name] = $claims->get($name)->getTimestamp();
            }
        }
        if ($claims->has('sub')) {
            $data['sub'] = $claims->get('sub');
        }

        return new InspectedToken($client, $id, null, $data);
    }

    private function refreshToken(string $value): ?InspectedToken
    {
        $this->setEncryptionKey($this->encrypter->getKey());
        try {
            $data = json_decode($this->decrypt($value), true, 32, JSON_THROW_ON_ERROR);
        } catch (\LogicException | \JsonException $e) {
            return null;
        }

        $id = $data['refresh_token_id'] ?? null;
        $accessId = $data['access_token_id'] ?? null;
        $expiry = $data['expire_time'] ?? null;
        if (!is_string($id) || !is_string($accessId) || !is_int($expiry) || $expiry <= time()) {
            return null;
        }
        $row = $this->refresh->find($id);
        if (!$row || $row->revoked || $row->expires_at?->isPast() || $row->access_token_id !== $accessId) {
            return null;
        }
        // A refresh token may outlive its access token.
        $client = (string) ($data['client_id'] ?? '');
        if ($client === '' || !$this->clients->findActive($client)) {
            return null;
        }
        $access = $this->tokens->find($accessId);
        if ($access && (string) $access->client_id !== $client) {
            return null;
        }

        return new InspectedToken($client, $accessId, $id, array_filter([
            'exp' => $expiry,
            'scope' => implode(' ', $data['scopes'] ?? []),
            'sub' => isset($data['user_id']) ? (string) $data['user_id'] : null,
        ], fn ($value) => $value !== null));
    }

    public function revoke(InspectedToken $token): void
    {
        $access = $token->refreshId === null || config('openid.revoke_access_with_refresh');
        $cascade = $token->refreshId === null && config('openid.revoke_refresh_with_access');
        $connection = Passport::token()->getConnection();
        $connection->transaction(function () use ($token, $access, $cascade, $connection) {
            if ($token->refreshId !== null) {
                $this->refresh->revokeRefreshToken($token->refreshId);
            } elseif ($cascade) {
                $this->refresh->revokeRefreshTokensByAccessTokenId($token->accessId);
            }
            if ($access && !$this->bridge->isAccessTokenRevoked($token->accessId)) {
                $this->bridge->revokeAccessToken($token->accessId);
            }
            $event = new TokenRevoked($token->accessId, $token->refreshId, $access, $cascade);
            $connection->afterCommit(fn () => event($event));
        });
    }
}
