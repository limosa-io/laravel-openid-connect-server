<?php

namespace Idaas\Passport;

use Idaas\Passport\Tokens\TokenEndpoint;
use Illuminate\Http\Request;

class IntrospectionController
{
    public function introspect(Request $request, TokenEndpoint $endpoint)
    {
        return $endpoint->handle($request, 'introspection');
    }
}
