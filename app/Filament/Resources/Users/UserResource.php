<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users;

use App\Actions\Users\CancelInvite;
use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Actions\Users\ResendInvite;
use App\Actions\Users\ResetTwoFactor;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Exceptions\LastAdminException;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    private const string ONLY_ANOTHER_ADMIN = 'You are signed out, and only another admin can undo this.';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->description(fn (User $record): string => $record->email)
                    ->searchable(['name', 'email'])
                    ->sortable(),
                TextColumn::make('role')
                    ->badge(),
                TextColumn::make('status')
                    ->badge()
                    ->description(fn (User $record): ?string => match (true) {
                        $record->status !== UserStatus::Invited => null,
                        $record->invite_expires_at?->isFuture() => 'Link expires '.$record->invite_expires_at->diffForHumans(),
                        default => 'Link expired',
                    }),
                IconColumn::make('two_factor')
                    ->label('Two-factor login')
                    ->state(fn (User $record): bool => $record->app_authentication_secret !== null)
                    ->boolean()
                    ->tooltip(fn (bool $state): string => $state ? 'Set up' : 'Not set up'),
            ])
            ->filters([
                SelectFilter::make('status')->options(UserStatus::class),
            ])
            ->defaultSort('name')
            ->stackedOnMobile()
            ->recordActions([
                ActionGroup::make([
                    self::resendInviteAction(),
                    self::cancelInviteAction(),
                    self::changeRoleAction(Role::Admin),
                    self::changeRoleAction(Role::Member),
                    self::resetTwoFactorAction(),
                    self::reactivateAction(),
                    self::deactivateAction(),
                ])->label(fn (User $record): string => "Actions for {$record->name}"),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
        ];
    }

    private static function resendInviteAction(): Action
    {
        return Action::make('resendInvite')
            ->label('Resend invite')
            ->icon(Heroicon::OutlinedEnvelope)
            ->authorize('resendInvite')
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Resend the invite to {$record->name}?")
            ->modalDescription('This makes a new link. The old one stops working.')
            ->modalSubmitActionLabel('Resend')
            ->schema([
                ConfirmPasswordInput::make()->visible(fn (User $record): bool => $record->role === Role::Admin),
            ])
            ->action(function (User $record, ListUsers $livewire, ResendInvite $resendInvite): void {
                $livewire->announceInvite($resendInvite->handle(self::actor(), $record));
            });
    }

    private static function cancelInviteAction(): Action
    {
        return Action::make('cancelInvite')
            ->label('Cancel invite')
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->authorize('cancelInvite')
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Cancel the invite to {$record->name}?")
            ->modalDescription('Their link stops working and they are removed from this list.')
            ->modalSubmitActionLabel('Cancel invite')
            ->modalCancelActionLabel('Keep it')
            ->action(function (User $record, CancelInvite $cancelInvite): void {
                $cancelInvite->handle(self::actor(), $record);
                self::notifyDone('Invite cancelled');
            });
    }

    private static function changeRoleAction(Role $to): Action
    {
        $label = $to === Role::Admin ? 'Make admin' : 'Make member';

        return Action::make($to === Role::Admin ? 'makeAdmin' : 'makeMember')
            ->label($label)
            ->icon(Heroicon::OutlinedShieldCheck)
            ->authorize('changeRole')
            ->visible(fn (User $record): bool => $record->role !== $to)
            ->modalWidth(Width::Medium)
            ->modalHeading(fn (User $record): string => $to === Role::Admin
                ? "Make {$record->name} an admin?"
                : "Make {$record->name} a member?")
            ->modalDescription(fn (User $record): string => match (true) {
                $to === Role::Admin => 'They can manage users and settings. They are signed out so the change takes effect.',
                $record->is(self::actor()) => self::ONLY_ANOTHER_ADMIN,
                default => 'They lose access to users and settings, and are signed out.',
            })
            ->modalSubmitActionLabel($label)
            ->schema([ConfirmPasswordInput::make()])
            ->action(function (User $record, ChangeUserRole $changeUserRole) use ($to): void {
                self::unlessLastAdmin(
                    fn () => $changeUserRole->handle(self::actor(), $record, $to),
                    "{$record->name} is now ".($to === Role::Admin ? 'an admin' : 'a member'),
                );
            });
    }

    private static function resetTwoFactorAction(): Action
    {
        return Action::make('resetTwoFactor')
            ->label('Reset two-factor login')
            ->icon(Heroicon::OutlinedDevicePhoneMobile)
            ->authorize('resetTwoFactor')
            ->modalWidth(Width::Medium)
            ->modalHeading(fn (User $record): string => "Reset two-factor login for {$record->name}?")
            ->modalDescription('They are signed out, and set up a new authenticator app when they next sign in.')
            ->modalSubmitActionLabel('Reset')
            ->schema([ConfirmPasswordInput::make()])
            ->action(function (User $record, ResetTwoFactor $resetTwoFactor): void {
                $resetTwoFactor->handle(self::actor(), $record);
                self::notifyDone('Two-factor login reset');
            });
    }

    private static function reactivateAction(): Action
    {
        return Action::make('reactivate')
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('reactivate')
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Reactivate {$record->name}?")
            ->modalSubmitActionLabel('Reactivate')
            ->modalDescription('They can sign in again with their old password and authenticator app.')
            ->action(function (User $record, ReactivateUser $reactivateUser): void {
                $reactivateUser->handle(self::actor(), $record);
                self::notifyDone("{$record->name} can sign in again");
            });
    }

    private static function deactivateAction(): Action
    {
        return Action::make('deactivate')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->authorize('deactivate')
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Deactivate {$record->name}?")
            ->modalDescription(fn (User $record): string => $record->is(self::actor())
                ? self::ONLY_ANOTHER_ADMIN
                : "They are signed out and can't sign in until an admin reactivates them.")
            ->modalSubmitActionLabel('Deactivate')
            ->action(function (User $record, DeactivateUser $deactivateUser): void {
                self::unlessLastAdmin(
                    fn () => $deactivateUser->handle(self::actor(), $record),
                    "{$record->name} can't sign in any more",
                );
            });
    }

    private static function unlessLastAdmin(callable $change, string $done): void
    {
        try {
            $change();
        } catch (LastAdminException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        self::notifyDone($done);
    }

    private static function notifyDone(string $title): void
    {
        // Filament prints titles as HTML, and people choose their own names.
        Notification::make()->title(e($title))->success()->send();
    }

    private static function actor(): User
    {
        /** @var User */
        return Auth::user();
    }
}
