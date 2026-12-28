<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Board\BoardTransaction;
use App\Actions\Cards\SetCardLabels;
use App\Actions\Cards\UpdateCard;
use App\Models\Agent;
use App\Models\Card;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_card')]
#[Title('Edit a card')]
#[Description('Changes the title, description, project or labels of a card. What you leave out stays as it is. To move a card, use move_card.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateCardTool extends CardChangeTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'version' => $schema->integer()->description('The "version" from when you last read the card. Required with "title" or "description", so you don\'t undo a change you haven\'t seen.'),
            'title' => $schema->string()->description('The new title, at most 255 characters.'),
            'description' => $schema->string()->description('The whole new description, in Markdown. It replaces the old one. Give "" to clear it.'),
            'project' => $schema->union(['string', 'integer'])->description('The name or ID of the project to put it in. Give "" for no project.'),
            'labels' => $schema->array()->items($schema->union(['string', 'integer']))->description('The names or IDs of every label the card should have. It replaces the old set, so include the ones to keep. A new name creates a label.'),
        ];
    }

    public function handle(Request $request, BoardTransaction $board, UpdateCard $updateCard, SetCardLabels $setLabels): Response|ResponseFactory
    {
        return $this->changeCard($request, function (Agent|User $actor, Card $card) use ($request, $board, $updateCard, $setLabels): void {
            $this->ignoreBlanks($request, 'version', 'labels');
            $request->validate([
                'version' => ['nullable', 'integer'],
                'title' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:100000'],
                'labels' => ['nullable', 'array', 'max:50'],
            ]);

            $isGiven = fn (string $argument): bool => $request->get($argument) !== null;
            $title = $isGiven('title') ? trim($request->get('title')) : null;
            $changesText = $title !== null || $isGiven('description');

            if ($title === '') {
                throw ValidationException::withMessages(['title' => 'A card needs a title.']);
            }

            if ($changesText && ! $isGiven('version')) {
                throw ValidationException::withMessages(['version' => 'To change the title or description, give the "version" that get_card shows.']);
            }

            if (! $changesText && ! $isGiven('project') && ! $isGiven('labels')) {
                throw ValidationException::withMessages(['card' => 'Give at least one thing to change: "title", "description", "project" or "labels".']);
            }

            $board->run(function () use ($request, $actor, $card, $updateCard, $setLabels, $isGiven, $title, $changesText): void {
                $card = Card::withTrashed()->findOrFail($card->id);

                if ($changesText || $isGiven('project')) {
                    $updateCard->handle(
                        $actor,
                        $card,
                        $changesText ? (int) $request->get('version') : $card->version,
                        $title ?? $card->title,
                        match ($request->get('description')) {
                            null => $card->description,
                            '' => null,
                            default => $request->get('description'),
                        },
                        $isGiven('project') ? $this->lookup->projectForCard($request->get('project')) : $card->project,
                    );
                }

                if ($isGiven('labels')) {
                    $setLabels->handle($actor, $card, $this->lookup->labelNames($request->get('labels')));
                }
            });
        });
    }
}
