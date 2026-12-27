<?php

declare(strict_types=1);

namespace App\Notifications;

use Filament\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;

class ResetPasswordNotification extends ResetPassword implements ShouldBeEncrypted {}
