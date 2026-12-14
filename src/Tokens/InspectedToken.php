<?php

namespace Idaas\Passport\Tokens;

final class InspectedToken
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $accessId,
        public readonly ?string $refreshId,
        public readonly array $claims,
    ) {
    }

    public function type(): string
    {
        return $this->refreshId === null ? 'access_token' : 'refresh_token';
    }
}
