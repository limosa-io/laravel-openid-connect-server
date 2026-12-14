<?php

namespace Idaas\Passport\Tokens;

use Laravel\Passport\Client;

class OwnerPolicy implements TokenPolicy
{
    public function canIntrospect(Client $client, InspectedToken $token): bool
    {
        return (string) $client->getKey() === $token->clientId;
    }

    public function canRevoke(Client $client, InspectedToken $token): bool
    {
        return (string) $client->getKey() === $token->clientId;
    }

    public function additionalClaims(Client $client, InspectedToken $token): array
    {
        return [];
    }
}
