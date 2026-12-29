<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ActivityEvent;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property ActivityEvent $event
 * @property array<string, scalar|null>|null $properties
 * @property Carbon $created_at
 */
#[Fillable(['event', 'actor_type', 'actor_id', 'actor_name', 'subject_type', 'subject_id', 'subject_name', 'properties', 'via'])]
class Activity extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => ActivityEvent::class,
            'properties' => 'array',
        ];
    }

    /**
     * The card that was added or removed as a blocker. The reader may not be allowed to see it.
     */
    public function blockerKey(): ?string
    {
        $key = $this->properties['blocker'] ?? null;

        return $key === null ? null : (string) $key;
    }

    /**
     * What changed, for the events that say more than their label.
     */
    public function detail(): ?string
    {
        $value = fn (string $name): string => (string) ($this->properties[$name] ?? '');

        if ($this->subject_type === 'admin_token') {
            return $this->adminTokenDetail();
        }

        $detail = match ($this->event) {
            ActivityEvent::AppConnected => "{$value('app')} · {$value('access')}",
            ActivityEvent::AppDisconnected => $value('app'),
            ActivityEvent::CardMoved,
            ActivityEvent::UserRenamed,
            ActivityEvent::UserRoleChanged => "{$value('from')} → {$value('to')}",
            ActivityEvent::BlockerAdded,
            ActivityEvent::BlockerRemoved => $value('blocker'),
            ActivityEvent::CardCreated,
            ActivityEvent::CardReordered,
            ActivityEvent::CardRestored => "In {$value('list')}",
            ActivityEvent::TokenCreated,
            ActivityEvent::TokenEdited => implode(' · ', array_filter([
                in_array($value('previous_name'), ['', $this->subject_name], true) ? null : "Was {$value('previous_name')}",
                $value('agents'),
                $this->properties['projects'] ?? 'All projects',
                $value('access'),
            ])),
            ActivityEvent::WebhookCreated,
            ActivityEvent::WebhookEdited => implode(' · ', array_filter([
                in_array($value('previous_name'), ['', $this->subject_name], true) ? null : "Was {$value('previous_name')}",
                $value('address_changed') === '1' ? 'New address and secret' : null,
                $value('lists') ?: 'No lists',
                $value('agents'),
                $this->properties['projects'] ?? 'All projects',
                $value('includes_text') === '1' ? 'With card text' : null,
            ])),
            ActivityEvent::WebhookPaused => $value('reason'),
            ActivityEvent::CardEdited => Str::ucfirst($value('changed')),
            ActivityEvent::CardLabelsChanged => implode('; ', array_filter([
                $value('added') === '' ? null : "Added {$value('added')}",
                $value('removed') === '' ? null : "Removed {$value('removed')}",
            ])),
            ActivityEvent::CardReleased,
            ActivityEvent::WatcherAdded,
            ActivityEvent::WatcherRemoved => $value('agent'),
            ActivityEvent::AgentEdited,
            ActivityEvent::LabelEdited,
            ActivityEvent::ListEdited,
            ActivityEvent::ProjectEdited => $value('previous_name') === $this->subject_name
                ? Str::ucfirst(str_replace('_', ' ', $value('changed')))
                : "Was {$value('previous_name')}",
            ActivityEvent::ProjectLinkAdded,
            ActivityEvent::ProjectLinkRemoved => $value('link'),
            ActivityEvent::ProjectLinkEdited,
            ActivityEvent::ProjectLinkMoved => "{$value('link')}, was {$value('from')}",
            ActivityEvent::LinkEdited => $value('state') === '' ? '' : "Pull request {$value('state')}",
            ActivityEvent::ListsReordered => $value('order'),
            ActivityEvent::UserInvited => "{$value('email')}, {$value('role')}",
            ActivityEvent::InviteCancelled => $value('email'),
            ActivityEvent::UserProjectLimitsChanged => match ($this->properties['projects'] ?? null) {
                null => 'All projects',
                '' => 'No projects',
                default => $value('projects'),
            },
            default => '',
        };

        return $detail === '' ? null : $detail;
    }

    private function adminTokenDetail(): string
    {
        $value = fn (string $name): string => (string) ($this->properties[$name] ?? '');

        return $this->event === ActivityEvent::AdminToolCalled
            ? "{$value('tool')} · from {$value('ip')}"
            : implode(' · ', array_filter([
                'Admin token',
                in_array($value('previous_name'), ['', $this->subject_name], true) ? null : "Was {$value('previous_name')}",
                $value('allowed_ips') ?: 'Any IP address',
            ]));
    }
}
