<?php

declare(strict_types=1);

namespace App\Filament\Resources\Labels;

use App\Actions\Labels\DeleteLabel;
use App\Actions\Labels\UpdateLabel;
use App\Exceptions\LabelExistsException;
use App\Exceptions\LimitReachedException;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ColorPicker;
use App\Filament\Resources\Labels\Pages\ListLabels;
use App\Models\Card;
use App\Models\Label;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LabelResource extends Resource
{
    use RunsActions;

    protected static ?string $model = Label::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 2;

    /**
     * @return Builder<Label>
     */
    public static function getEloquentQuery(): Builder
    {
        return Label::query()->withCount(['cards' => self::onlyVisible(...)]);
    }

    /**
     * @param  Builder<Card>  $query
     */
    private static function onlyVisible(Builder $query): void
    {
        $query->visibleTo(self::actor());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Label')
                    ->badge()
                    ->extraAttributes(fn (Label $record): array => ['data-color' => $record->color->value])
                    ->searchable()
                    ->sortable(),
                TextColumn::make('cards_count')
                    ->label('Cards'),
            ])
            ->searchPlaceholder('Search labels')
            ->defaultSort('name')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->emptyStateHeading('No labels yet')
            ->recordActions([
                self::editAction(),
                self::deleteAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLabels::route('/'),
        ];
    }

    /**
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    // Some invisible characters pass "required", but labels drop them.
                    if (is_string($value) && Label::normalize($value) === '') {
                        $fail('Give the label a name.');
                    }
                }),
            ColorPicker::make(),
        ];
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->button()
            ->color('gray')
            ->authorize('update')
            ->modalHeading('Edit label')
            ->modalDescription(fn (Label $record): string => 'Changes show on '.self::cardCount($record).'.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save label')
            ->fillForm(fn (Label $record): array => $record->only(['name', 'color']))
            ->schema(self::fields())
            ->action(function (Label $record, array $data, UpdateLabel $updateLabel): void {
                self::explainRefusal(fn () => $updateLabel->handle(self::actor(), $record, $data['name'], $data['color']));
                self::notifyDone('Label saved');
            });
    }

    private static function deleteAction(): Action
    {
        return Action::make('delete')
            ->link()
            ->color('gray')
            ->authorize('delete')
            ->requiresConfirmation()
            ->modalHeading(fn (Label $record): string => "Delete {$record->name}?")
            ->modalDescription(fn (Label $record): string => 'It comes off '.self::cardCount($record).'. The cards stay.')
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Delete label')->color('danger'))
            ->action(function (Label $record, DeleteLabel $deleteLabel): void {
                $deleteLabel->handle(self::actor(), $record);
                self::notifyDone('Label deleted');
            });
    }

    /**
     * @param  Closure(): mixed  $save
     */
    public static function explainRefusal(Closure $save): void
    {
        try {
            $save();
        } catch (LabelExistsException|LimitReachedException $exception) {
            throw ValidationException::withMessages(['mountedActions.0.data.name' => $exception->getMessage()]);
        }
    }

    private static function cardCount(Label $label): string
    {
        return Str::plural('card', (int) $label->getAttribute('cards_count'), prependCount: true);
    }
}
