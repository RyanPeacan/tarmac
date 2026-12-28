<?php

declare(strict_types=1);

namespace App\Actions\Activity;

use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;

class RecordActivity
{
    /**
     * @param  User|null  $actor  Null when the change was made by a command on the server.
     * @param  array<string, scalar|null>  $properties  Never a secret: admins and agents can read these.
     */
    public function handle(ActivityEvent $event, User|Project|BoardList|Card $subject, ?User $actor, array $properties = []): void
    {
        Activity::create([
            'event' => $event,
            'actor_type' => $actor?->getMorphClass(),
            'actor_id' => $actor?->getKey(),
            'actor_name' => $actor?->name,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'subject_name' => $subject instanceof Card ? $subject->key : $subject->name,
            'properties' => $properties ?: null,
        ]);
    }
}
