<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ActivityKind: string implements HasLabel
{
    case Cards = 'cards';
    case Claims = 'claims';
    case Comments = 'comments';
    case Lists = 'lists';
    case Projects = 'projects';
    case Labels = 'labels';
    case Agents = 'agents';
    case Webhooks = 'webhooks';
    case Users = 'users';

    public function getLabel(): string
    {
        return match ($this) {
            self::Agents => 'Agents and tokens',
            self::Users => 'Users and sign-in',
            default => ucfirst($this->value),
        };
    }

    /**
     * @return list<ActivityEvent>
     */
    public function events(): array
    {
        return array_values(array_filter(
            ActivityEvent::cases(),
            fn (ActivityEvent $event): bool => $event->kind() === $this,
        ));
    }
}
