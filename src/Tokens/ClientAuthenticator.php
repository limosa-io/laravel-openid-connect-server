<?php

namespace Idaas\Passport\Tokens;

use Illuminate\Http\Request;
use Laravel\Passport\Client;

interface ClientAuthenticator
{
    /** Return the enabled authentication methods implemented by this authenticator. */
    public function methods(): array;

    public function authenticate(Request $request): ?Client;
}
