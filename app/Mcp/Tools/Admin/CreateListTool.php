<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Actions\Lists\CreateList;
use App\Actions\Requests\HandleOnce;
use App\Enums\Color;
use App\Models\BoardList;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('create_list')]
#[Title('Create a list')]
#[Description('Adds a list at the end of the board.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateListTool extends ListSettingsTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The name, at most 255 characters.')->required(),
            ...$this->settings($schema),
            'request_id' => $this->requestIdSchema($schema),
        ];
    }

    public function handle(Request $request, HandleOnce $handleOnce, CreateList $createList): Response|ResponseFactory
    {
        return $this->attempt(function () use ($request, $handleOnce, $createList): array {
            $this->validateSettings($request);
            $request->validate(['name' => ['required', 'string', 'max:255']]);

            $admin = $this->caller->admin();
            $sendsLandingWebhooks = $request->boolean('sends_landing_webhooks');
            $resendMinutes = $this->resendMinutes($request, $sendsLandingWebhooks);

            $list = $this->once($handleOnce, $request, $admin, fn (): BoardList => $createList->handle(
                $admin,
                trim($request->get('name')),
                Color::from($request->get('color') ?? Color::Blue->value),
                $request->boolean('finished'),
                $sendsLandingWebhooks,
                $resendMinutes,
                $request->boolean('sends_comment_webhooks'),
            ));

            return ['list' => $list->only(['id', 'name']), 'lists' => $this->answers->lists()];
        });
    }
}
