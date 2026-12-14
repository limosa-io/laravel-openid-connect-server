<?php

namespace Idaas\Passport\Tokens;

interface TokenInspector
{
    public function inspect(string $token, ?string $hint): ?InspectedToken;

    public function revoke(InspectedToken $token): void;
}
