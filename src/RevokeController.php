<?php

namespace Idaas\Passport;

use Idaas\Passport\Tokens\TokenEndpoint;
use Illuminate\Http\Request;

class RevokeController
{
    public function index(Request $request, TokenEndpoint $endpoint)
    {
        return $endpoint->handle($request, 'revocation');
    }
}
