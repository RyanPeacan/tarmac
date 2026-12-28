<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Lists\CreateStartingLists;
use App\Actions\Users\CreateFirstAdmin;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('tarmac:install')]
#[Description('Create the first admin and the starting lists')]
class InstallCommand extends Command
{
    public function handle(CreateFirstAdmin $createFirstAdmin, CreateStartingLists $createStartingLists): int
    {
        if (User::query()->where('role', Role::Admin)->exists()) {
            $this->components->error('Tarmac already has an admin. Invite other people from the Users screen.');

            return self::FAILURE;
        }

        $createFirstAdmin->handle(
            name: text('Your name', required: true, validate: ['name' => ['max:255']]),
            email: text('Your email address', required: true, validate: ['email' => ['email', 'max:255', 'unique:users']]),
            password: password('Choose a password', required: true, validate: ['password' => [Password::default()]]),
        );

        $createStartingLists->handle();

        $this->components->info('Sign in at '.route('filament.app.auth.login').' to set up two-factor login.');

        return self::SUCCESS;
    }
}
