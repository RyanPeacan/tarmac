<?php

declare(strict_types=1);

use App\Enums\Color;
use App\Models\User;
use Filament\Facades\Filament;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('loads nothing from other sites', function (string $path) {
    if (! str_starts_with($path, '/login')) {
        actingAs(User::factory()->admin()->create());
    }

    preg_match_all('~<(?:link|script|img)[^>]+(?:href|src)="(https?://[^"]+)"~', (string) get($path)->assertOk()->getContent(), $matches);

    expect($matches[1])->not->toBeEmpty()->each->toStartWith(url('/'));
})->with(['/login', '/', '/projects', '/labels', '/lists', '/users', '/activity']);

it('lets people pick the theme and starts with that of the system', function () {
    actingAs(User::factory()->create());

    get('/projects')->assertSee('fi-theme-switcher');
    expect(Filament::getPanel('app')->getDefaultThemeMode()->value)->toBe('system');
});

it('has a colour in the theme for every colour people can pick', function () {
    $css = file_get_contents(resource_path('css/app.css')).file_get_contents(resource_path('css/tokens.css'));

    foreach (Color::cases() as $color) {
        expect($css)->toContain("[data-color='{$color->value}']")
            ->and(substr_count($css, "--pick-{$color->value}: #"))->toBe(2);
    }
});
