<?php

namespace OpenIDConnect\Tests\Fixtures;

use OpenIDConnect\Repositories\IdentityRepository;

class ApplicationIdentityRepository extends IdentityRepository
{
    public function __construct()
    {
        parent::__construct(ApplicationIdentity::class);
    }
}
