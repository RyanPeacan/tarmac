<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;

class ProjectLimitFields
{
    /**
     * @return list<Component>
     */
    public static function make(string $label): array
    {
        return [
            Radio::make('project_scope')
                ->label('Projects')
                ->options(['all' => 'All projects', 'selected' => 'Selected projects'])
                ->descriptions([
                    'all' => 'Includes future projects, and cards without a project.',
                    'selected' => 'Hides every other project, and cards without a project.',
                ])
                ->default('all')
                ->required()
                ->live(),
            CheckboxList::make('projects')
                ->label($label)
                ->options(fn (): array => Project::query()->orderBy('name')->pluck('name', 'id')->all())
                ->helperText(fn (CheckboxList $component): ?HtmlString => $component->getOptions() === []
                    ? new TextWithLink('There are no projects yet.', 'Add a project', ProjectResource::getUrl())
                    : null)
                ->columns(2)
                ->required()
                ->visible(fn (Get $get): bool => $get('project_scope') === 'selected'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>|null Null means every project, and cards without one.
     */
    public static function ids(array $data): ?array
    {
        return $data['project_scope'] === 'all' ? null : array_values(array_map(intval(...), $data['projects']));
    }
}
