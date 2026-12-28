<?php

namespace Pixalink\SocialitePixalink\Tests;

use Illuminate\Foundation\Auth\User;

class TestUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}
