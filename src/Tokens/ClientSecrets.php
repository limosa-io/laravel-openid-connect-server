<?php

namespace Idaas\Passport\Tokens;

use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

class ClientSecrets implements ClientAuthenticator
{
    public function __construct(private ClientRepository $clients)
    {
    }

    public function methods(): array
    {
        return array_values(array_intersect(
            ['client_secret_basic', 'client_secret_post'], config('openid.auth_methods')
        ));
    }

    public function authenticate(Request $request): ?Client
    {
        $body = $request->request->all();
        $header = $request->header('Authorization');
        if ($header !== null) {
            if (!in_array('client_secret_basic', $this->methods(), true)
                || isset($body['client_secret']) || !preg_match('/^Basic +(\S+)$/iD', $header, $match)) {
                return null;
            }
            $pair = explode(':', (string) base64_decode($match[1], true), 2);
            if (count($pair) !== 2) {
                return null;
            }
            [$id, $secret] = array_map('urldecode', $pair);
            if (isset($body['client_id']) && $body['client_id'] !== $id) {
                return null;
            }
        } elseif (in_array('client_secret_post', $this->methods(), true)) {
            $id = $body['client_id'] ?? null;
            $secret = $body['client_secret'] ?? null;
        } else {
            return null;
        }

        if (!is_string($id) || $id === '' || !is_string($secret) || $secret === '') {
            return null;
        }
        $client = $this->clients->findActive($id);
        if (!$client || (string) $client->getKey() !== $id || !$client->confidential()
            || $client->public === 'public' || $client->token_endpoint_auth_method === 'none') {
            return null;
        }
        $valid = Passport::$hashesClientSecrets
            ? password_verify($secret, $client->secret)
            : hash_equals($client->secret, $secret);

        return $valid ? $client : null;
    }
}
