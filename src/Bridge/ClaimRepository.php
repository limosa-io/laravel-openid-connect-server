<?php

namespace Idaas\Passport\Bridge;

use Idaas\OpenID\Repositories\ClaimRepositoryInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

class ClaimRepository implements ClaimRepositoryInterface
{

    public static $scopeClaims =  [
        'profile' => ['name', 'family_name', 'given_name', 'middle_name', 'nickname', 'preferred_username', 'profile', 'picture', 'website', 'gender', 'birthdate', 'zoneinfo', 'locale', 'updated_at'],
        'email' => ['email', 'email_verified'],
        'address' => ['address'],
        'phone' => ['phone_number', 'phone_number_verified'],
    ];

    public function getScopeClaims()
    {
        return self::$scopeClaims;
    }

    public function getClaimEntityByIdentifier($identifier, $type, $essential)
    {
        return new ClaimEntity($identifier, $type, $essential);
    }

    public function getClaimsByScope(ScopeEntityInterface $scope): iterable
    {
        $scope = $scope->getIdentifier();

        $result = [];

        $map = $this->getScopeClaims();

        if (isset($map[$scope])) {
            foreach ($map[$scope] as $claim) {
                $result[] = $this->getClaimEntityByIdentifier(
                    $claim,
                    ClaimEntity::TYPE_USERINFO,
                    false
                );
            }
        }

        return array_values(array_filter($result));
    }

    public function claimsRequestToEntities(?array $json = null)
    {
        $result = [];

        foreach ([ClaimEntity::TYPE_ID_TOKEN, ClaimEntity::TYPE_USERINFO] as $type) {
            if ($json != null && isset($json[$type])) {
                foreach ($json[$type] as $claim => $properties) {
                    $result[] = $this->getClaimEntityByIdentifier(
                        $claim,
                        $type,
                        isset($properties) && isset($properties['essential']) ? $properties['essential'] : false
                    );
                }
            }
        }

        return array_values(array_filter($result));
    }
}
