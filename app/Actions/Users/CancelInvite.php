<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CancelInvite
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User $actor, User $user): void
    {
        DB::transaction(function () use ($actor, $user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            Gate::forUser($actor)->authorize('cancelInvite', $user);

            $this->recordActivity->handle(ActivityEvent::InviteCancelled, $user, $actor, ['email' => $user->email]);

            $user->delete();
        });
    }
}
