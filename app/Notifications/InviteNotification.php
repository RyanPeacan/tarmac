<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Actions\Users\SendInvite;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

class InviteNotification extends Notification
{
    public function __construct(
        #[SensitiveParameter] public readonly string $link,
        public readonly string $invitedBy,
    ) {}

    /**
     * @return array<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $app = config()->string('app.name');

        return (new MailMessage)
            ->subject("You're invited to {$app}")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->invitedBy} invited you to {$app}.")
            ->action('Accept the invite', $this->link)
            ->line('The link works once and expires after '.SendInvite::VALID_FOR_HOURS.' hours.')
            ->line("If you weren't expecting this, you can ignore it.");
    }
}
