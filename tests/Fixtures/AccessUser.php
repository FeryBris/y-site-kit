<?php

namespace YSiteKit\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use YSiteKit\Access\HasRoles;

class AccessUser extends User
{
    use HasRoles;

    protected $table = 'users';
}
