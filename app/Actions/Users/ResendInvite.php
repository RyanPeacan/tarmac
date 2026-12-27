<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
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
        $user->refresh();
        Gate::forUser($actor)->authorize('resendInvite', $user);

        $this->recordActivity->handle(ActivityEvent::InviteResent, $user, $actor);

        return $this->sendInvite->handle($user, $actor);
    }
}
