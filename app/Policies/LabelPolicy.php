<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Label;
use App\Models\User;

/**
 * Labels are shared by every project, so someone with project limits can't change
 * one that cards they don't see may use. SetCardLabels lets them add new ones.
 */
class LabelPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isActive();
    }

    public function create(User $actor): bool
    {
        return $actor->isActive();
    }

    public function update(User $actor, Label $label): bool
    {
        return ! $actor->projectAccess()->isLimited();
    }

    public function delete(User $actor, Label $label): bool
    {
        return $this->update($actor, $label);
    }
}
