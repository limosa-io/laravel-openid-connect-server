<?php

namespace Idaas\Passport\Bridge;

use Idaas\OpenID\Repositories\AccessTokenRepositoryInterface;
use Idaas\OpenID\Repositories\ClaimRepositoryInterface;
use Laravel\Passport\Bridge\AccessTokenRepository as LaravelAccessTokenRepository;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;

class AccessTokenRepository extends LaravelAccessTokenRepository implements AccessTokenRepositoryInterface
{
    public function storeClaims(AccessTokenEntityInterface $token, array $claims)
    {
        if (!$claims) {
            return;
        }

        $model = $this->tokenRepository->find($token->getIdentifier());
        $rows = array_map(fn (ClaimEntity $claim) => $claim->jsonSerialize(), ClaimEntity::fromJsonArray($claims));

        // Passport's stock model has no claims cast. Respect an application's
        // existing cast or mutator and never encode JSON twice.
        if (!$model->hasCast('claims')
            && !$model->hasSetMutator('claims')
            && !$model->hasAttributeSetMutator('claims')) {
            $model->mergeCasts(['claims' => 'array']);
        }
        $model->claims = $rows;
        $model->saveOrFail();
    }

    public function getAccessToken($id)
    {
        $token = $this->tokenRepository->find($id);
        if (!$token) {
            return null;
        }

        $claims = ClaimEntity::fromJsonArray($token->claims ?? [], app(ClaimRepositoryInterface::class));
        $entity = new AccessToken(
            $token->user_id,
            collect($token->scopes)->map(fn ($scope) => new Scope($scope))->all(),
            new Client($token->client_id, '', '', false),
            $claims
        );
        $entity->setIdentifier($token->getKey());

        return $entity;
    }
}
