<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

trait RunsActions
{
    public static function actor(): User
    {
        /** @var User */
        return Auth::user();
    }

    public static function notifyDone(string $title): void
    {
        // Filament prints titles as HTML, and people choose the names in them.
        Notification::make()->title(e($title))->success()->send();
    }

    public static function notifyProblem(string $title, string $body): void
    {
        Notification::make()->title(e($title))->body(e($body))->danger()->send();
    }
}
