<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\Webhook;
use Illuminate\Auth\Access\Response;

class WebhookPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAdministrate();
    }

    public function create(User $actor): bool
    {
        return $actor->canAdministrate();
    }

    public function update(User $actor, Webhook $webhook): bool
    {
        return $actor->canAdministrate();
    }

    /**
     * Whether it can be told about other things, or at another address.
     */
    public function retarget(User $actor, Webhook $webhook): Response
    {
        return $webhook->includes_text && ! $actor->isAdmin()
            ? Response::deny('This webhook includes card text, so only its name can be changed here. The rest can be changed on the website.')
            : Response::allow();
    }

    public function includeText(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function delete(User $actor, Webhook $webhook): bool
    {
        return $actor->canAdministrate();
    }
}
