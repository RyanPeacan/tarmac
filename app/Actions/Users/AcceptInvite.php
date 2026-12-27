<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\UserStatus;
use App\Exceptions\InvalidInviteException;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

class AcceptInvite
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function find(#[SensitiveParameter] string $token): ?User
    {
        return $this->query($token)->first();
    }

    /**
     * @throws InvalidInviteException
     */
    public function handle(#[SensitiveParameter] string $token, string $name, #[SensitiveParameter] string $password): User
    {
        return DB::transaction(function () use ($token, $name, $password): User {
            $user = $this->query($token)->lockForUpdate()->first() ?? throw new InvalidInviteException;

            $user->forceFill([
                'name' => $name,
                'password' => $password,
                'status' => UserStatus::Active,
                'email_verified_at' => now(),
                'invite_token_hash' => null,
                'invite_expires_at' => null,
            ])->save();

            $this->recordActivity->handle(ActivityEvent::InviteAccepted, $user, $user);

            return $user;
        });
    }

    /**
     * @return Builder<User>
     */
    private function query(#[SensitiveParameter] string $token): Builder
    {
        return User::query()
            ->where('invite_token_hash', SendInvite::hash($token))
            ->where('status', UserStatus::Invited)
            ->where('invite_expires_at', '>', now());
    }
}
