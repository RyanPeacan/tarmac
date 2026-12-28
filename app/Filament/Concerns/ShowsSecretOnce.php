<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Width;
use SensitiveParameter;

/**
 * For a page with a secretAction() that is made from secretDialog().
 */
trait ShowsSecretOnce
{
    private ?string $newSecret = null;

    public function showSecret(#[SensitiveParameter] string $secret): void
    {
        // Not an argument of the action, because a link to this page can set those.
        $this->newSecret = $secret;
        $this->replaceMountedAction('secret');
    }

    private function secretDialog(): Action
    {
        return Action::make('secret')
            ->modalWidth(Width::TwoExtraLarge)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->beforeFormFilled(function (Action $action): void {
                if ($this->newSecret === null) {
                    $action->cancel();
                }
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('I have copied it');
    }

    private function tokenDialog(string $path): Action
    {
        return $this->secretDialog()
            ->modalHeading('Copy this token now')
            ->modalDescription("You won't see it again. If you lose it, replace the token.")
            ->fillForm(fn (): array => [
                'secret' => $this->newSecret,
                'address' => url($path),
            ])
            ->schema([
                TextInput::make('secret')
                    ->label('Token')
                    ->readOnly()
                    ->extraAttributes(['class' => 'is-mono'])
                    ->copyable(),
                TextInput::make('address')
                    ->label('MCP address')
                    ->helperText('Connect over HTTP, with the header "Authorization: Bearer" and the token.')
                    ->readOnly()
                    ->extraAttributes(['class' => 'is-mono'])
                    ->copyable(),
            ]);
    }
}
