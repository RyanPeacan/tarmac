<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

class UpdateProfile
{
    public function __construct(private RecordActivity $recordActivity) {}

    public function handle(User $user, string $name, #[SensitiveParameter] ?string $password): void
    {
        DB::transaction(function () use ($user, $name, $password): void {
            $previousName = $user->name;
            $user->name = $name;

            if ($password !== null) {
                $user->password = $password;
            }

            $user->save();

            if ($user->wasChanged('name')) {
                $this->recordActivity->handle(ActivityEvent::UserRenamed, $user, $user, [
                    'from' => $previousName,
                    'to' => $name,
                ]);
            }

            if ($password !== null) {
                $this->recordActivity->handle(ActivityEvent::UserPasswordChanged, $user, $user);
            }
        });
    }
}
