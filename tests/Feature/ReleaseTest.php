<?php

declare(strict_types=1);

use App\Mcp\Servers\AdminServer;
use App\Mcp\Servers\TarmacServer;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * @return list<string>
 */
function markdownFiles(): array
{
    return [
        ...glob(base_path('*.md')) ?: [],
        ...glob(base_path('docs/*.md')) ?: [],
        ...glob(base_path('docs/*/*.md')) ?: [],
    ];
}

it('gives both MCP servers the newest version in the changelog', function (string $server) {
    preg_match('/^## (\d+\.\d+\.\d+)/m', (string) file_get_contents(base_path('CHANGELOG.md')), $newest);

    expect((new ReflectionClass($server))->getAttributes(Version::class)[0]->newInstance()->value)->toBe($newest[1]);
})->with([TarmacServer::class, AdminServer::class]);

it('links only to files and headings that exist', function () {
    $broken = [];

    foreach (markdownFiles() as $file) {
        $text = (string) file_get_contents($file);
        preg_match_all('/(?:\]\(|src="|srcset="|href=")(?![a-z]+:)([^)"\s]*)/', $text, $links);

        foreach ($links[1] as $link) {
            [$path, $heading] = [...explode('#', $link, 2), null];
            $target = $path === '' ? $file : dirname($file).'/'.$path;

            if (! file_exists($target) || ($heading !== null && ! in_array($heading, headings($target), true))) {
                $broken[] = basename($file).": {$link}";
            }
        }
    }

    expect($broken)->toBe([]);
});

/**
 * @return list<string> As GitHub writes them in links.
 */
function headings(string $file): array
{
    preg_match_all('/^#+ (.+)$/m', (string) file_get_contents($file), $headings);

    return array_map(
        fn (string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\w\- ]/u', '', mb_strtolower($heading))),
        $headings[1],
    );
}
