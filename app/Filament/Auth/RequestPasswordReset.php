<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Filament\Actions\Action;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use SensitiveParameter;

class RequestPasswordReset extends BaseRequestPasswordReset
{
    #[Exposed]
    public function request(): void
    {
        // Without a mail service, Laravel would write the link to the log.
        if (! config()->boolean('tarmac.sends_email')) {
            Notification::make()
                ->title("This site can't send email")
                ->body('Ask the person who runs it to reset your password.')
                ->warning()
                ->send();

            return;
        }

        parent::request();
    }

    #[Unexposed]
    public function getHeading(): string
    {
        return 'Reset your password';
    }

    #[Unexposed]
    public function getSubheading(): string
    {
        return "Enter your email address and we'll send you a link to choose a new password.";
    }

    #[Unexposed]
    public function loginAction(): Action
    {
        return parent::loginAction()->label('Back to sign in')->icon(null);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getRequestFormAction()->label('Send reset link'),
            $this->loginAction(),
        ];
    }

    protected function getFailureNotification(string $status): ?Notification
    {
        if ($status !== Password::INVALID_USER) {
            return parent::getFailureNotification($status);
        }

        // Answer exactly as if the account existed.
        $this->form->fill();

        return $this->getSentNotification(Password::RESET_LINK_SENT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return ['email' => Str::lower($data['email'])];
    }
}
