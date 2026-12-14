<?php

namespace Idaas\Passport\Tokens;

use Laravel\Passport\Client;

interface TokenPolicy
{
    public function canIntrospect(Client $client, InspectedToken $token): bool;

    public function canRevoke(Client $client, InspectedToken $token): bool;

    public function additionalClaims(Client $client, InspectedToken $token): array;
}
