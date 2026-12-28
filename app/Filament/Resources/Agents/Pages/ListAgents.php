<?php

declare(strict_types=1);

namespace App\Filament\Resources\Agents\Pages;

use App\Filament\Resources\Agents\AgentResource;
use App\Models\Agent;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ListAgents extends ListRecords
{
    protected static string $resource = AgentResource::class;

    protected ?string $subheading = 'The names agents use on cards, comments and moves.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New agent')
                ->icon(Heroicon::Plus)
                ->authorize('create', Agent::class)
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Create agent')
                ->schema(AgentResource::fields())
                ->action(function (array $data): void {
                    AgentResource::save(new Agent, $data);
                    AgentResource::notifyDone('Agent created');
                }),
        ];
    }
}
