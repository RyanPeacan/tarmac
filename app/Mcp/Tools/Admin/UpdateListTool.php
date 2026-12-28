<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Board\BoardTransaction;
use App\Actions\Lists\UpdateList;
use App\Enums\Color;
use App\Models\BoardList;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_list')]
#[Title('Edit a list')]
#[Description('Changes the name, colour or behaviour of a list. What you leave out stays as it is. When you mark a list as finished, cards that waited for the ones in it can go ahead.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateListTool extends ListSettingsTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'list' => $schema->union(['string', 'integer'])->description('The name or ID of the list.')->required(),
            'name' => $schema->string()->description('The new name, at most 255 characters.'),
            ...$this->settings($schema),
        ];
    }

    public function handle(Request $request, BoardTransaction $board, UpdateList $updateList): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $board, $updateList): array {
            $this->validateSettings($request);
            $request->validate(['name' => ['nullable', 'string', 'max:255']]);

            if (Arr::whereNotNull(Arr::only($request->all(), ['name', 'color', 'finished', 'sends_landing_webhooks', 'resend_minutes', 'sends_comment_webhooks'])) === []) {
                throw ValidationException::withMessages(['list' => 'Give at least one thing to change.']);
            }

            if ($request->get('name') !== null && blank($request->get('name'))) {
                throw ValidationException::withMessages(['name' => 'A list needs a name.']);
            }

            $list = $board->run(function () use ($request, $updateList): BoardList {
                $list = $this->lookup->list($request->get('list'));
                $sendsLandingWebhooks = $request->boolean('sends_landing_webhooks', $list->sends_landing_webhooks);

                return $updateList->handle(
                    $this->caller->admin(),
                    $list,
                    trim($request->get('name') ?? $list->name),
                    Color::from($request->get('color') ?? $list->color->value),
                    $request->boolean('finished', $list->is_finished),
                    $sendsLandingWebhooks,
                    $this->resendMinutes($request, $sendsLandingWebhooks, $list->resend_minutes),
                    $request->boolean('sends_comment_webhooks', $list->sends_comment_webhooks),
                );
            });

            return ['list' => $list->only(['id', 'name']), 'lists' => $this->answers->lists()];
        });
    }
}
