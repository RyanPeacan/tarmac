<?php

declare(strict_types=1);

namespace App\Webhooks;

use App\Filament\Pages\ShowCard;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;

/**
 * What every event about a card tells a webhook: names, keys and IDs, but no card text.
 */
class CardData
{
    /**
     * @param  User|Agent|null  $actor  Null when the server did it.
     * @return array<string, mixed>
     */
    public static function for(Card $card, BoardList $list, User|Agent|null $actor): array
    {
        return [
            'card' => ['key' => $card->key, 'url' => ShowCard::getUrl(['cardKey' => $card->key])],
            'list' => $list->only(['id', 'name']),
            'project' => $card->project === null ? null : [...$card->project->only(['id', 'name', 'repo']), 'links' => $card->project->describeLinks()],
            'actor' => [
                'type' => match (true) {
                    $actor === null => 'server',
                    $actor instanceof Agent => 'agent',
                    default => 'person',
                },
                'name' => $actor?->name,
            ],
        ];
    }
}
