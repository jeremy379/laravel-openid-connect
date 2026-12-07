<?php

namespace OpenIDConnect\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

class ApplicationUser extends User implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'users';
    protected $guarded = [];
    public $timestamps = false;
}
