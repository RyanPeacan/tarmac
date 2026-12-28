<?php

declare(strict_types=1);

namespace App\Actions\AdminTokens;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\AdminToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UpdateAdminToken
{
    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * @param  list<string>  $allowedIps  Addresses and ranges. Empty means any.
     */
    public function handle(User $actor, AdminToken $token, string $name, array $allowedIps): void
    {
        DB::transaction(function () use ($actor, $token, $name, $allowedIps): void {
            $actor->lockWhileSignedIn();
            $token = AdminToken::query()->lockForUpdate()->findOrFail($token->id);
            Gate::forUser($actor)->authorize('update', $token);

            $previousName = $token->name;
            $token->update(['name' => $name, 'allowed_ips' => $allowedIps]);

            if ($token->wasChanged()) {
                $this->recordActivity->handle(ActivityEvent::TokenEdited, $token, $actor, [
                    ...$token->describeForActivity(),
                    'previous_name' => $previousName,
                ]);
            }
        });
    }
}
