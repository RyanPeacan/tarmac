<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Lists\CreateStartingLists;
use App\Actions\Users\CreateFirstAdmin;
use App\Enums\Role;
use App\Enums\StartingLists;
use App\Models\BoardList;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\Rules\Password;
use Laravel\Passport\Passport;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

#[Signature('tarmac:install')]
#[Description('Create the first admin, the starting lists and the keys that sign chat apps in')]
class InstallCommand extends Command
{
    public function handle(CreateFirstAdmin $createFirstAdmin, CreateStartingLists $createStartingLists): int
    {
        if (BoardList::query()->doesntExist()) {
            $createStartingLists->handle(StartingLists::from(select(
                'Which lists do you want to start with?',
                options: collect(StartingLists::cases())->mapWithKeys(fn (StartingLists $set): array => [$set->value => $set->getLabel()])->all(),
                default: StartingLists::General->value,
                hint: 'Pick the second for agents that plan, build and open pull requests.',
            )));
        }

        if (blank(config('passport.private_key')) && ! file_exists(Passport::keyPath('oauth-private.key'))) {
            if ($this->callSilently('passport:keys') !== self::SUCCESS) {
                $this->components->error('The keys that sign chat apps in could not be created. Remove any oauth-*.key file from storage/ and try again.');

                return self::FAILURE;
            }

            $this->components->info('Created the keys that sign chat apps in.');
        }

        if (User::query()->where('role', Role::Admin)->exists()) {
            $this->components->error('Tarmac already has an admin. Invite other people from the Users screen.');

            return self::FAILURE;
        }

        $createFirstAdmin->handle(
            name: text('Your name', required: true, validate: ['name' => ['max:255']]),
            email: text('Your email address', required: true, validate: ['email' => ['email', 'max:255', 'unique:users']]),
            password: password('Choose a password', required: true, validate: ['password' => [Password::default()]]),
        );

        $this->components->info('Sign in at '.route('filament.app.auth.login').' to set up two-factor login.');

        return self::SUCCESS;
    }
}
