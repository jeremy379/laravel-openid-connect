<?php

namespace OpenIDConnect\Tests\Fixtures;

use League\OAuth2\Server\Entities\Traits\EntityTrait;
use OpenIDConnect\Interfaces\IdentityEntityInterface;

class ApplicationIdentity implements IdentityEntityInterface
{
    use EntityTrait;

    public function getClaims(array $scopes = []): array
    {
        return [
            'email' => 'user@example.test',
            'email_verified' => true,
            'name' => 'Test User',
            'org_id' => 'example-organization',
        ];
    }
}
