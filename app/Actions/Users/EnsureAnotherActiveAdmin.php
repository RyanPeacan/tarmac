<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Exceptions\LastAdminException;
use App\Models\User;

class EnsureAnotherActiveAdmin
{
    /**
     * Call this first in the transaction that takes an admin away: it locks the
     * active admins, so two changes at once can't remove the last two.
     *
     * @throws LastAdminException
     */
    public function handle(User $user): void
    {
        $admins = User::query()
            ->where('role', Role::Admin)
            ->where('status', UserStatus::Active)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($admins->all() === [$user->id]) {
            throw new LastAdminException;
        }
    }
}
