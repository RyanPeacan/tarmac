<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

class CreateFirstAdmin
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(string $name, string $email, #[SensitiveParameter] string $password): User
    {
        return DB::transaction(function () use ($name, $email, $password): User {
            $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
            $user->forceFill([
                'role' => Role::Admin,
                'status' => UserStatus::Active,
                'email_verified_at' => now(),
            ])->save();

            $this->recordActivity->handle(ActivityEvent::AppInstalled, $user, null);

            return $user;
        });
    }
}
