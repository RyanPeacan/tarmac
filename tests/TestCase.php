<?php

declare(strict_types=1);

namespace Tests;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function be(Authenticatable $user, $guard = null): static
    {
        if ($user instanceof User) {
            $this->withSession([Authenticate::SESSION_KEY => $user->session_version]);
        }

        return parent::be($user, $guard);
    }
}
