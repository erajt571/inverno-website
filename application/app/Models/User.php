<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

final class User extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;

    public $incrementing = false;

    protected $rememberTokenName = null;

    public function getPasskeyUsername(): string
    {
        return 'Inverno Studio';
    }

    public function getPasskeyDisplayName(): string
    {
        return 'Owner';
    }
}
