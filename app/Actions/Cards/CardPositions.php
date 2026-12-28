<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Enums\CardPlace;
use App\Exceptions\InvalidPlaceException;
use App\Models\BoardList;
use App\Models\Card;
use Illuminate\Database\Eloquent\Builder;

/**
 * Works out positions in a list. Call it inside a BoardTransaction.
 *
 * Archived, deleted and hidden cards count too, so nothing ties with them when they return.
 */
class CardPositions
{
    public const int GAP = 65536;

    public function bottom(BoardList $list): int
    {
        return (int) $this->cards($list)->max('position') + self::GAP;
    }

    /**
     * @param  Card|null  $anchor  The card to place it before or after.
     *
     * @throws InvalidPlaceException
     */
    public function find(Card $card, BoardList $list, CardPlace $place, ?Card $anchor): int
    {
        return match ($place) {
            CardPlace::Top => (int) $this->cards($list)->min('position') - self::GAP,
            CardPlace::Bottom => $this->bottom($list),
            CardPlace::Before, CardPlace::After => $this->beside(
                $card,
                $list,
                $anchor ?? throw new InvalidPlaceException,
                $place === CardPlace::Before,
            ),
        };
    }

    private function beside(Card $card, BoardList $list, Card $anchor, bool $before): int
    {
        $neighbour = $this->neighbour($card, $list, $anchor, $before);

        if ($neighbour !== null && abs($anchor->position - $neighbour) < 2) {
            $this->renumber($list);
            $anchor->refresh();
            $neighbour = $this->neighbour($card, $list, $anchor, $before);
        }

        $neighbour ??= $anchor->position + ($before ? -2 : 2) * self::GAP;

        return $anchor->position + intdiv($neighbour - $anchor->position, 2);
    }

    private function neighbour(Card $card, BoardList $list, Card $anchor, bool $before): ?int
    {
        $others = $this->cards($list)->whereKeyNot($card->id);
        $position = $before
            ? $others->where('position', '<', $anchor->position)->max('position')
            : $others->where('position', '>', $anchor->position)->min('position');

        return $position === null ? null : (int) $position;
    }

    private function renumber(BoardList $list): void
    {
        foreach ($this->cards($list)->ordered()->pluck('id') as $index => $id) {
            Card::withTrashed()->whereKey($id)->toBase()->update(['position' => ($index + 1) * self::GAP]);
        }
    }

    /**
     * @return Builder<Card>
     */
    private function cards(BoardList $list): Builder
    {
        return Card::withTrashed()->where('list_id', $list->id);
    }
}
