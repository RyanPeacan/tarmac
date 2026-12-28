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
        config(self::signingKeys());
    }

    /**
     * @return array<string, string>
     */
    private static function signingKeys(): array
    {
        static $keys = null;

        if ($keys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            openssl_pkey_export($key, $private);
            $keys = ['passport.private_key' => $private, 'passport.public_key' => openssl_pkey_get_details($key)['key']];
        }

        return $keys;
    }

    public function be(Authenticatable $user, $guard = null): static
    {
        if ($user instanceof User) {
            $this->withSession([Authenticate::SESSION_KEY => $user->session_version]);
        }

        return parent::be($user, $guard);
    }
}
