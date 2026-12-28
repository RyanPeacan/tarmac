<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Filament\Actions\Action;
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
}
