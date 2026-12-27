<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Actions\Users\AcceptInvite as AcceptInviteAction;
use App\Exceptions\InvalidInviteException;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * @property-read Schema $form
 */
class AcceptInvite extends SimplePage
{
    use RestrictsFileUploadsToSchemaComponents;
    use WithRateLimiting;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    #[Locked]
    public string $token = '';

    #[Locked]
    public bool $isValid = false;

    public function mount(#[SensitiveParameter] string $token, AcceptInviteAction $acceptInvite): void
    {
        if (Filament::auth()->check()) {
            Notification::make()
                ->title("You're already signed in")
                ->body('To use the invite link, sign out first or open it in a private window.')
                ->warning()
                ->send();

            $this->redirect(Filament::getUrl());

            return;
        }

        $user = $acceptInvite->find($token);

        $this->token = $token;
        $this->isValid = $user !== null;
        $this->form->fill(['name' => $user?->name, 'email' => $user?->email]);
    }

    public function accept(AcceptInviteAction $acceptInvite): void
    {
        try {
            $this->rateLimit(10);
        } catch (TooManyRequestsException $exception) {
            Notification::make()
                ->title("Too many attempts. Try again in {$exception->secondsUntilAvailable} seconds.")
                ->danger()
                ->send();

            return;
        }

        $data = $this->form->getState();

        try {
            $user = $acceptInvite->handle($this->token, $data['name'], $data['password']);
        } catch (InvalidInviteException) {
            $this->isValid = false;

            return;
        }

        Filament::auth()->login($user);
        session()->regenerate();

        $this->redirect(Filament::getUrl());
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('email')
                ->label('Email address')
                ->disabled(),
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->autocomplete('name'),
            TextInput::make('password')
                ->password()
                ->revealable()
                ->required()
                ->rule(Password::default())
                ->helperText('At least 12 characters.')
                ->autocomplete('new-password')
                ->autofocus(),
            TextInput::make('password_confirmation')
                ->label('Confirm password')
                ->password()
                ->revealable()
                ->required()
                ->same('password')
                ->dehydrated(false)
                ->autocomplete('new-password'),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('accept')
                ->footer([
                    Actions::make([
                        Action::make('accept')->label('Create account')->submit('accept'),
                    ])->fullWidth(),
                ])
                ->visible(fn (): bool => $this->isValid),
            Actions::make([
                Action::make('login')->label('Go to sign in')->url(Filament::getLoginUrl()),
            ])
                ->fullWidth()
                ->visible(fn (): bool => ! $this->isValid),
        ]);
    }

    public function getTitle(): string
    {
        return $this->isValid ? 'Create your account' : "This invite link doesn't work";
    }

    public function getSubheading(): string
    {
        return $this->isValid
            ? 'Next, you set up two-factor login with an authenticator app.'
            : 'It may have expired, been used or been replaced. Ask an admin for a new one.';
    }
}
