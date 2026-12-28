<?php

declare(strict_types=1);

namespace App\Actions\Activity;

use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Models\AdminToken;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Label;
use App\Models\McpClient;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;

class RecordActivity
{
    /**
     * Also keeps an agent's claim on the card alive.
     *
     * @param  User|Agent|null  $actor  Null when the change was made by a command on the server.
     * @param  array<string, scalar|null>  $properties  Never a secret, nor text that could hold one: admins and agents can read these, and they outlive the card.
     */
    public function handle(ActivityEvent $event, User|Project|BoardList|Card|Label|Agent|McpClient|AdminToken|Webhook $subject, User|Agent|null $actor, array $properties = []): void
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
            'via' => $actor?->via(),
        ]);

        if ($subject instanceof Card && $actor instanceof Agent && $subject->isClaimedBy($actor)) {
            $subject->forceFill(['claim_active_at' => now()])->save();
        }
    }
}
