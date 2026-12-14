<?php

namespace Idaas\Passport\Tokens;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TokenEndpoint
{
    public function __construct(
        private ClientAuthenticator $auth,
        private TokenInspector $tokens,
        private TokenPolicy $policy,
    ) {
    }

    public function handle(Request $request, string $operation)
    {
        abort_unless(config("openid.$operation"), 404);
        $client = $this->auth->authenticate($request);
        if (!$client) {
            $headers = in_array('client_secret_basic', $this->auth->methods(), true)
                ? ['WWW-Authenticate' => 'Basic realm="oauth"'] : [];
            return new JsonResponse(['error' => 'invalid_client'], 401, $headers);
        }

        $body = $request->request->all();
        $value = $body['token'] ?? null;
        $hint = $body['token_type_hint'] ?? null;
        if (!is_string($value) || $value === '' || ($hint !== null && !is_string($hint))) {
            return new JsonResponse(['error' => 'invalid_request'], 400);
        }

        $token = $this->tokens->inspect($value, $hint);
        if ($token && !in_array($token->type(), config('openid.token_types'), true)) {
            if ($operation === 'revocation' && $this->policy->canRevoke($client, $token)) {
                return new JsonResponse(['error' => 'unsupported_token_type'], 400);
            }
            $token = null;
        }

        if ($operation === 'revocation') {
            if ($token && $this->policy->canRevoke($client, $token)) {
                $this->tokens->revoke($token);
            }
            return response('', 200);
        }

        $data = ['active' => false];
        if ($token && $this->policy->canIntrospect($client, $token)) {
            $data = ['active' => true, 'client_id' => $token->clientId, 'token_type' => $token->type()]
                + $token->claims + $this->policy->additionalClaims($client, $token);
        }

        return new JsonResponse($data, 200, ['Cache-Control' => 'no-store']);
    }
}
