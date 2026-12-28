<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Renders the texts of one page within a limit on time and size. People and agents can write
 * text that is slow or huge once rendered, and a page that fails can't be opened to remove it.
 */
class MarkdownPage
{
    private const int SECONDS = 2;

    private const int LONGEST_HTML = 1_000_000;

    /**
     * Shorter texts render faster than the cache answers.
     */
    private const int SHORT_TEXT = 2_000;

    private readonly float $until;

    private int $bytesLeft = self::LONGEST_HTML;

    public function __construct()
    {
        $this->until = microtime(true) + self::SECONDS;
    }

    public function toHtml(string $markdown): HtmlString
    {
        $html = $this->render($markdown);

        if ($html === null || strlen($html) > $this->bytesLeft) {
            return $this->excerpt($markdown);
        }

        $this->bytesLeft -= strlen($html);

        return new HtmlString($html);
    }

    private function render(string $markdown): ?string
    {
        if (strlen($markdown) <= self::SHORT_TEXT) {
            return Markdown::toHtml($markdown)->toHtml();
        }

        $key = 'markdown:'.Markdown::VERSION.':'.hash('sha256', $markdown);
        $html = Cache::get($key);

        if ($html === null && microtime(true) < $this->until) {
            $html = Markdown::toHtml($markdown)->toHtml();
            // An empty string marks a text that never fits.
            $html = strlen($html) > self::LONGEST_HTML ? '' : $html;
            Cache::put($key, $html, now()->addDay());
        }

        return is_string($html) && $html !== '' ? $html : null;
    }

    private function excerpt(string $markdown): HtmlString
    {
        return new HtmlString(
            '<p class="is-plain">'.e(Str::limit($markdown, 500)).'</p>'
            .'<p class="card-quiet">Only the start is shown, because there is too much text on this page.</p>',
        );
    }
}
