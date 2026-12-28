<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Users\InviteUser;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('invite_member')]
#[Title('Invite a member')]
#[Description('Emails someone a link to join as a member, with access to every project. The link works once, for 72 hours, and is never shown here.')]
#[IsDestructive(false)]
class InviteMemberTool extends AdminTool
{
    private const int INVITES_PER_HOUR = 20;

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Their name, at most 255 characters.')->required(),
            'email' => $schema->string()->description('Their email address.')->required(),
        ];
    }

    public function handle(Request $request, InviteUser $inviteUser): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $inviteUser): array {
            $request->merge(['email' => is_string($request->get('email')) ? Str::lower(trim($request->get('email'))) : $request->get('email')]);
            $request->validate([
                'name' => ['required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
                'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            ], [
                'name.not_regex' => 'A name has to fit on one line.',
                'email.unique' => 'Someone with this address has already been added. list_users shows their status.',
            ]);

            // Each one sends an email to an address the agent chose.
            if (! RateLimiter::attempt("admin-invites:{$this->caller->client->id}", self::INVITES_PER_HOUR, fn (): bool => true, 3600)) {
                throw ValidationException::withMessages(['email' => 'This token can invite '.self::INVITES_PER_HOUR.' people an hour. Try again later, or ask an admin to invite them on the Users page.']);
            }

            // The link must not leave the server: whoever has it can become this person.
            $isEmailed = $inviteUser->handle($this->caller->admin(), trim($request->get('name')), $request->get('email'), Role::Member) === null;

            return [
                'user' => $this->answers->user(User::query()->where('email', $request->get('email'))->sole()),
                'emailed' => $isEmailed,
                ...($isEmailed ? [] : ['next_step' => 'The invite couldn\'t be emailed. Ask an admin to choose "Resend invite" on the Users page, which gives them a link to pass on.']),
            ];
        });
    }
}
