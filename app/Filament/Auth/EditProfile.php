<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Actions\Users\UpdateProfile;
use App\Models\User;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        /** @var TextInput $password */
        $password = $this->getPasswordFormComponent();

        return $schema->components([
            $this->getNameFormComponent(),
            $password->helperText('A new password also disconnects your chat apps and revokes your admin tokens.'),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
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
