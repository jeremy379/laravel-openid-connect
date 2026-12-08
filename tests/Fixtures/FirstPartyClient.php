<?php

namespace OpenIDConnect\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Client;

class FirstPartyClient extends Client
{
    public function skipsAuthorization(Authenticatable $user, array $scopes): bool
    {
        return true;
    }
}
