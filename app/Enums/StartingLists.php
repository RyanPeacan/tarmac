<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum StartingLists: string implements HasLabel
{
    case General = 'general';
    case Coding = 'coding';

    public function getLabel(): string
    {
        return "{$this->name}: ".implode(', ', $this->names());
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_column($this->lists(), 'name');
    }

    /**
     * @return list<array{name: string, color: Color, is_finished?: bool}>
     */
    public function lists(): array
    {
        return match ($this) {
            self::General => [
                ['name' => 'Backlog', 'color' => Color::Gray],
                ['name' => 'To do', 'color' => Color::Blue],
                ['name' => 'In progress', 'color' => Color::Yellow],
                ['name' => 'Review', 'color' => Color::Purple],
                ['name' => 'Done', 'color' => Color::Green, 'is_finished' => true],
            ],
            self::Coding => [
                ['name' => 'Backlog', 'color' => Color::Gray],
                ['name' => 'To do', 'color' => Color::Blue],
                ['name' => 'Needs Attention', 'color' => Color::Red],
                ['name' => 'In Progress', 'color' => Color::Yellow],
                ['name' => 'PR', 'color' => Color::Purple],
                ['name' => 'Done', 'color' => Color::Green, 'is_finished' => true],
            ],
        };
    }
}
