<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

class RecoverUser
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Only for the command on the server: nothing here checks who is asking.
     */
    public function handle(User $user, #[SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            $user->disconnectApps();
            $user->revokeAdminTokens();
            $user->revokeSessions()->forceFill([
                'password' => $password,
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
            ])->save();

            $this->recordActivity->handle(ActivityEvent::UserRecovered, $user, null);
        });

        RateLimiter::clear($user->loginRateLimitKey());
    }
}
