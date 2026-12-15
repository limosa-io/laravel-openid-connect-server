<?php

return [
    'introspection' => true,
    'preserve_claims_on_refresh' => true,
    'revocation' => true,
    'middleware' => ['throttle:60,1'],
    'auth_methods' => ['client_secret_basic', 'client_secret_post'],
    'token_types' => ['access_token', 'refresh_token'],
    'revoke_access_with_refresh' => true,
    'revoke_refresh_with_access' => false,
    'key_id' => '1',
];
