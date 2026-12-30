<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Lists\CreateStartingLists;
use App\Attachments\FileStore;
use App\Enums\Color;
use App\Enums\PullRequestState;
use App\Enums\StartingLists;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Comment;
use App\Models\Label;
use App\Models\Project;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo data for local use.
 */
class DatabaseSeeder extends Seeder
{
    public function run(CreateStartingLists $createStartingLists, FileStore $files): void
    {
        if (! app()->isLocal()) {
            throw new RuntimeException('Demo data is for local use only. Set APP_ENV to "local" to use it.');
        }

        if (Card::withTrashed()->exists()) {
            throw new RuntimeException('This board already has cards.');
        }

        DB::transaction(function () use ($createStartingLists, $files): void {
            $createStartingLists->handle();
            $this->createCards($files);
        });
    }

    private function createCards(FileStore $files): void
    {
        $website = Project::factory()->create(['name' => 'Example website', 'color' => Color::Blue, 'repo' => 'github.com/example/website']);
        $app = Project::factory()->create(['name' => 'Example app', 'color' => Color::Orange, 'repo' => 'github.com/example/app']);

        $cards = [
            'Backlog' => [
                ['Compare two search services', $website, ['research'], 'Compare what they cost, how fast they are and how well they handle typing mistakes. Recommend one.'],
                ['Order new stickers', null, [], 'We are almost out. Ask for a price for 500.'],
                ['Let people export their data', $app, ['feature'], 'One button that downloads everything as a CSV file.'],
            ],
            'To do' => [
                ['Write the accessibility statement', $website, ['docs'], 'One page that says which standard we follow, what does not work yet, and how to report a problem.'],
                ['Speed up the start screen', $app, ['feature'], 'It takes four seconds on an older phone. Find out why, and get it under two.'],
                ['Announce the new checkout', $website, ['docs'], 'A short post for the blog. Wait until people can use it.'],
            ],
            'In progress' => [
                ['Show an error when the form fails to send', $website, ['bug'], "When the contact form can't be sent, the page says nothing. People think their message arrived.\n\n**Done when**\n\n- The form says that sending failed, and keeps what was typed\n- A screen reader reads the error out"],
                ['Let people pay with a saved card', $app, ['feature'], 'Show the saved card first at checkout, with a way to use another one.'],
            ],
            'Review' => [
                ['Fix the time zone on reminders', $app, ['bug'], 'Reminders arrive at the wrong hour for people in another time zone than the server.'],
            ],
            'Done' => [
                ['Replace the old logo', $website, [], 'Use the new one in the header, the footer and the emails.'],
                ['Send a receipt after each payment', $app, ['feature'], 'An email with the amount, the date and what was bought.'],
            ],
        ];

        $made = [];

        $lists = BoardList::query()->get()->keyBy('name');

        $set = array_find(StartingLists::cases(), fn (StartingLists $set): bool => array_diff($set->names(), $lists->keys()->all()) === [])
            ?? throw new RuntimeException('Demo data needs one set of the lists that Tarmac starts with. '.implode('. ', array_map(fn (StartingLists $set): string => $set->getLabel(), StartingLists::cases())).'.');

        if ($set === StartingLists::Coding) {
            $lists['In progress'] = $lists['In Progress'];
            $lists['Review'] = $lists['PR'];
        }

        foreach ($cards as $listName => $listCards) {
            foreach ($listCards as [$title, $project, $labels, $description]) {
                $made[$title] = Card::factory()->for($lists[$listName], 'list')->create([
                    'title' => $title,
                    'description' => $description,
                    'project_id' => $project?->id,
                ]);
                $made[$title]->labels()->attach(array_map($this->label(...), $labels));
            }
        }

        $this->showAgentsAtWork($made);
        $this->linkPullRequests($made);

        // Last, because a rollback doesn't take stored files away.
        $this->setIcon($files, $website, 'website.png');
        $this->setIcon($files, $app, 'app.png');
    }

    /**
     * @param  array<string, Card>  $cards  By title.
     */
    private function showAgentsAtWork(array $cards): void
    {
        $builder = $this->agent('Builder', Color::Teal);
        $reviewer = $this->agent('Reviewer', Color::Purple);

        $form = $cards['Show an error when the form fails to send'];
        $this->claim($form, $builder);
        $form->checklistItems()->createMany([
            ['text' => 'Show the error above the form', 'is_done' => true],
            ['text' => 'Keep what was typed', 'is_done' => true],
            ['text' => 'Test it with a screen reader'],
        ]);
        $form->links()->create(['url' => 'https://example.com/contact', 'title' => 'The contact page']);
        $this->comment($form, $reviewer, 'The error disappears when someone starts to type again. Please keep it until the next try.', minutesAgo: 40);
        $this->comment($form, $builder, 'Good catch. It now stays until the form is sent again. Only the screen reader test is left.', minutesAgo: 12);

        $this->claim($cards['Let people pay with a saved card'], $builder);
        $cards['Announce the new checkout']->blockers()->attach($cards['Let people pay with a saved card']);
        $this->claim($cards['Fix the time zone on reminders'], $reviewer);
        $this->comment($cards['Fix the time zone on reminders'], $builder, 'Reminders now use the time zone of the person who gets them. Ready for review.', minutesAgo: 90);
    }

    /**
     * @param  array<string, Card>  $cards  By title.
     */
    private function linkPullRequests(array $cards): void
    {
        $cards['Show an error when the form fails to send']->links()->create(['url' => 'https://github.com/example/website/pull/12']);
        $cards['Fix the time zone on reminders']->links()->create(['url' => 'https://github.com/example/app/pull/34']);
        $cards['Send a receipt after each payment']->links()->make(['url' => 'https://github.com/example/app/pull/31'])
            ->forceFill(['pull_request_state' => PullRequestState::Merged])
            ->save();
    }

    private function setIcon(FileStore $files, Project $project, string $name): void
    {
        $content = fopen(__DIR__."/icons/{$name}", 'r') ?: throw new RuntimeException("Could not read the demo icon {$name}.");
        $file = $files->keepIcon($content);

        $project->forceFill(['icon_path' => $file['path'], 'icon_type' => $file['type'], 'icon_size' => $file['size']])->save();
    }

    private function label(string $name): int
    {
        return (Label::named($name) ?? Label::factory()->create(['name' => $name, 'color' => match ($name) {
            'bug' => Color::Red,
            'docs' => Color::Yellow,
            'feature' => Color::Green,
            default => Color::Gray,
        }]))->id;
    }

    private function agent(string $name, Color $color): Agent
    {
        return Agent::query()->get()->first(fn (Agent $agent): bool => $agent->isNamed($name)) ?? Agent::factory()->create(['name' => $name, 'color' => $color]);
    }

    private function claim(Card $card, Agent $agent): void
    {
        $card->forceFill(['claimed_by' => $agent->id, 'claim_active_at' => now(), 'claim_id' => (string) Str::ulid()])->save();
    }

    private function comment(Card $card, Agent $author, string $body, int $minutesAgo): void
    {
        $writtenAt = now()->subMinutes($minutesAgo);

        Comment::factory()->for($card)->for($author, 'author')->create(['body' => $body, 'created_at' => $writtenAt, 'updated_at' => $writtenAt]);
    }
}
