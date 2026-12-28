<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Users\RecoverUser;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;

#[Signature('tarmac:recover {email : The address the person signs in with}')]
#[Description('Set a new password and turn off two-factor login for someone who is locked out')]
class RecoverCommand extends Command
{
    public function handle(RecoverUser $recoverUser): int
    {
        $user = User::query()->where('email', Str::lower((string) $this->argument('email')))->first();

        if (! $user?->isActive()) {
            $this->components->error('No active person signs in with that address.');

            return self::FAILURE;
        }

        $hasAdminTokens = $user->adminTokens()->exists();

        $recoverUser->handle(
            $user,
            password("Choose a new password for {$user->name}", required: true, validate: ['password' => [Password::default()]]),
        );

        $this->components->info('Done. They set up two-factor login again when they sign in.'.($hasAdminTokens ? ' Their admin tokens are revoked.' : ''));

        return self::SUCCESS;
    }
}
