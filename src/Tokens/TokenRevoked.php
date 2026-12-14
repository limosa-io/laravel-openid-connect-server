<?php

namespace Idaas\Passport\Tokens;

/** Cache invalidation notification without the submitted credential. */
final class TokenRevoked
{
    public function __construct(
        public readonly string $accessId,
        public readonly ?string $refreshId,
        public readonly bool $accessRevoked,
        public readonly bool $allLinkedRefreshRevoked,
    ) {
    }
}
