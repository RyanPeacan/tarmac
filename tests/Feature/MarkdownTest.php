<?php

declare(strict_types=1);

use App\Support\Markdown;
use App\Support\MarkdownPage;
use Illuminate\Support\Facades\Cache;

it('shows ordinary Markdown', function () {
    $html = Markdown::toHtml("# Title\n\n**Bold** and `code`\n\n- [x] Done\n\n| A |\n|---|\n| B |")->toHtml();

    expect($html)->toContain('<h1>Title</h1>', '<strong>Bold</strong>', '<code>code</code>', 'type="checkbox"', '<td>B</td>');
});

it('keeps links to web pages and email addresses', function (string $markdown, string $url) {
    expect(Markdown::toHtml($markdown)->toHtml())->toContain("<a href=\"{$url}\"");
})->with([
    ['[x](https://example.com)', 'https://example.com'],
    ['[x](HTTP://example.com)', 'HTTP://example.com'],
    ['[x](mailto:ada@example.com)', 'mailto:ada@example.com'],
    ['https://example.com/a', 'https://example.com/a'],
    ['<https://example.com>', 'https://example.com'],
]);

it('drops every other link but keeps its text', function (string $markdown) {
    expect(Markdown::toHtml($markdown)->toHtml())->not->toContain('<a')->toContain('text');
})->with([
    '[text](javascript:alert(1))',
    '[text](JaVaScRiPt:alert(1))',
    '[text](java&#115;cript:alert(1))',
    '[text](<java&Tab;script:alert(1)>)',
    '[text](<&#1;javascript:alert(1)>)',
    "[text][1]\n\n[1]: javascript:alert(1)",
    '<javascript:text>',
    '[text](data:text/html,x)',
    '[text](vbscript:x)',
    '[text](ftp://example.com)',
    'ftp://example.com/text',
    '[text](//example.com)',
    '[text](/logout)',
]);

it('shows HTML as text', function (string $markdown) {
    expect(Markdown::toHtml($markdown)->toHtml())->not->toMatch('/<(script|img|iframe|b|a|svg)\b/i')->toContain('&lt;');
})->with([
    '<script>alert(1)</script>',
    'Hi <b onclick="alert(1)">there</b>',
    '<img src=x onerror=alert(1)>',
    "<iframe src=\"https://example.com\"></iframe>\n",
    '<a href="javascript:alert(1)">x</a>',
    "> <svg onload=alert(1)>\n",
    "| A |\n|---|\n| <script>x</script> |",
]);

it('never loads an image, but links to it', function (string $markdown, string $html) {
    expect(trim(Markdown::toHtml($markdown)->toHtml()))->toBe("<p>{$html}</p>");
})->with([
    ['![Chart](https://example.com/a.png)', '<a href="https://example.com/a.png">Chart</a>'],
    ['![](https://example.com/a.png)', '<a href="https://example.com/a.png">https://example.com/a.png</a>'],
    ["![Chart][1]\n\n[1]: https://example.com/a.png", '<a href="https://example.com/a.png">Chart</a>'],
    ['[![Chart](https://example.com/a.png)](https://example.com)', '<a href="https://example.com">Chart</a>'],
    ['![a [b](https://example.com/b)](https://example.com/a.png)', '<a href="https://example.com/a.png">a b</a>'],
    ['![Chart](data:image/svg+xml,x)', 'Chart'],
    ['![Chart](/a.png)', 'Chart'],
]);

it('stays quick with text made to be slow', function (string $markdown) {
    $startedAt = microtime(true);
    Markdown::toHtml($markdown);

    expect(microtime(true) - $startedAt)->toBeLessThan(5);
})->with([
    'nested quotes' => str_repeat('> ', 20_000).'x',
    'open brackets' => str_repeat('[', 20_000),
    'emphasis' => str_repeat('*a _b ', 10_000),
    'nested images' => str_repeat('![', 5_000).'x'.str_repeat('](https://example.com)', 5_000),
]);

it('renders a long text once a day', function () {
    $text = str_repeat('**long** ', 300);
    (new MarkdownPage)->toHtml($text);
    $key = 'markdown:'.Markdown::VERSION.':'.hash('sha256', $text);

    expect(Cache::get($key))->toContain('<strong>long</strong>');
    Cache::put($key, '<p>cached</p>');
    expect((new MarkdownPage)->toHtml($text)->toHtml())->toBe('<p>cached</p>');
});

it('shows the start of a text that does not fit on the page', function () {
    $page = new MarkdownPage;
    $quotes = str_repeat(str_repeat('>', 49)."<b>\n\n", 400);
    $html = collect(range(1, 5))->map(fn (int $number): string => $page->toHtml($number.$quotes)->toHtml());

    expect($html->first())->toContain('<blockquote>')
        ->and($html->last())->toStartWith('<p class="is-plain">5')->toContain('Only the start is shown')->not->toContain('<b>')
        ->and(strlen($html->join('')))->toBeLessThan(1_100_000)
        ->and($page->toHtml('**short**')->toHtml())->toContain('<strong>short</strong>');
});

it('shows the start of a text that never fits', function () {
    $text = str_repeat(str_repeat('>', 49)."a\n\n", 1_000);

    expect((new MarkdownPage)->toHtml($text)->toHtml())->toContain('Only the start is shown')
        ->and((new MarkdownPage)->toHtml($text)->toHtml())->toContain('Only the start is shown');
});
