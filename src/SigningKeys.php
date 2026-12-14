<?php

namespace Idaas\Passport;

use Idaas\OpenID\CryptKey;

interface SigningKeys
{
    public function getPrivateKey(): CryptKey;

    public function getPublicKey(): CryptKey;

    public function getAllPublicKeys();
}
