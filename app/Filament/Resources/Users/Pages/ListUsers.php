<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Actions\Users\InviteUser;
use App\Enums\Role;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected ?string $subheading = 'People who can sign in, and what they can see.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label('Invite someone')
                ->icon(Heroicon::Plus)
                ->modalDescription('They get a link that works once, for 72 hours.')
                ->authorize('invite', User::class)
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel('Send invite')
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('email')
                        ->label('Email address')
                        ->email()
                        ->required()
                        ->maxLength(255)
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (is_string($value) && User::query()->where('email', Str::lower(trim($value)))->exists()) {
                                $fail('Someone with this address has already been added.');
                            }
                        }),
                    Select::make('role')
                        ->options(Role::class)
                        ->default(Role::Member)
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live(),
                    ConfirmPasswordInput::make()
                        ->visible(fn (Get $get): bool => $get('role') === Role::Admin),
                ])
                ->action(function (array $data, InviteUser $inviteUser): void {
                    /** @var User $actor */
                    $actor = Auth::user();

                    $this->announceInvite($inviteUser->handle($actor, $data['name'], $data['email'], $data['role']));
                }),
        ];
    }

    /**
     * @param  string|null  $link  The invite link, when it couldn't be emailed.
     */
    public function announceInvite(?string $link): void
    {
        if ($link === null) {
            Notification::make()->title('Invite sent')->success()->send();

            return;
        }

        $this->replaceMountedAction('inviteLink', ['link' => $link]);
    }

    public function inviteLinkAction(): Action
    {
        return Action::make('inviteLink')
            ->modalHeading('Copy the invite link')
            ->modalDescription("It couldn't be emailed, so send it yourself. You won't see it again. It works once, for 72 hours.")
            ->modalWidth(Width::Large)
            ->closeModalByClickingAway(false)
            ->fillForm(fn (array $arguments): array => ['link' => $arguments['link'] ?? null])
            ->schema([
                TextInput::make('link')
                    ->label('Invite link')
                    ->readOnly()
                    ->copyable(),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Done');
    }
}
