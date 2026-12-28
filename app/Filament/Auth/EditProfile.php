<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Actions\Users\UpdateProfile;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Models\User;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        /** @var TextInput $password */
        $password = $this->getPasswordFormComponent();

        /** @var User $user */
        $user = $this->getUser();

        return $schema->components([
            $this->getNameFormComponent(),
            $password->helperText($user->isAdmin()
                ? 'A new password also disconnects your chat apps and revokes your admin tokens.'
                : 'A new password also disconnects your chat apps.'),
            $this->getPasswordConfirmationFormComponent(),
            ConfirmPasswordInput::make('currentPassword')
                ->label('Current password')
                ->revealable()
                ->visible(fn (Get $get): bool => filled($get('password'))),
        ]);
    }

    /**
     * @param  User  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        app(UpdateProfile::class)->handle($record, $data['name'], $data['password'] ?? null);

        return $record;
    }
}
