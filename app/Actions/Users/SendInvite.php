<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use App\Notifications\InviteNotification;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

class SendInvite
{
    public const int VALID_FOR_HOURS = 72;

    private const string TOKEN_PREFIX = 'tarmac_invite_';

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Replaces any earlier link.
     */
    public function newLink(User $user): string
    {
        $token = self::TOKEN_PREFIX.Str::random(40);

        $user->forceFill([
            'invite_token_hash' => self::hash($token),
            'invite_expires_at' => now()->addHours(self::VALID_FOR_HOURS),
        ])->save();

        return route('filament.app.invite', ['token' => $token]);
    }

    /**
     * @param  string  $link  From newLink().
     * @return string|null The link when it couldn't be emailed. Show it to the admin once.
     */
    public function handle(User $user, User $invitedBy, #[SensitiveParameter] string $link): ?string
    {
        if (! config()->boolean('tarmac.sends_email')) {
            return $link;
        }

        try {
            // Never queued, because the queue would store the link in plain text.
            $user->notifyNow(new InviteNotification($link, $invitedBy->name));
        } catch (Throwable $exception) {
            report($exception);

            return $link;
        }

        return null;
    }
}
