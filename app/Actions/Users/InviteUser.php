<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class InviteUser
{
    public function __construct(
        private RecordActivity $recordActivity,
        private SendInvite $sendInvite,
    ) {}

    /**
     * @return string|null The link when it couldn't be emailed. Show it to the admin once.
     */
    public function handle(User $actor, string $name, string $email, Role $role): ?string
    {
        [$user, $link] = DB::transaction(function () use ($actor, $name, $email, $role): array {
            $actor->lockWhileSignedIn();
            Gate::forUser($actor)->authorize($role === Role::Admin ? 'inviteAdmin' : 'invite', User::class);

            $user = new User(['name' => $name, 'email' => $email]);
            $user->forceFill(['role' => $role, 'status' => UserStatus::Invited])->save();

            $this->recordActivity->handle(ActivityEvent::UserInvited, $user, $actor, [
                'email' => $user->email,
                'role' => $role->value,
            ]);

            return [$user, $this->sendInvite->newLink($user)];
        });

        return $this->sendInvite->handle($user, $actor, $link);
    }
}
