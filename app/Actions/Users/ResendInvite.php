<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ResendInvite
{
    public function __construct(
        private RecordActivity $recordActivity,
        private SendInvite $sendInvite,
    ) {}

    /**
     * @return string|null The link when it couldn't be emailed. Show it to the admin once.
     */
    public function handle(User $actor, User $user): ?string
    {
        [$user, $link] = DB::transaction(function () use ($actor, $user): array {
            $actor->lockWhileSignedIn($user);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            Gate::forUser($actor)->authorize('resendInvite', $user);

            $this->recordActivity->handle(ActivityEvent::InviteResent, $user, $actor);

            return [$user, $this->sendInvite->newLink($user)];
        });

        return $this->sendInvite->handle($user, $actor, $link);
    }
}
