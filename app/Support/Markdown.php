<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;

class Markdown
{
    /**
     * Raise it when the rendering changes, or pages keep showing the old HTML.
     */
    private const int VERSION = 1;

    private const int LONG_TEXT = 2_000;

    /**
     * Turns text from people and agents into HTML that is safe to show on a page.
     *
     * @param  float|null  $until  After this moment, as in microtime(), text that would take long is shown as it was typed.
     */
    public static function toHtml(string $markdown, ?float $until = null): HtmlString
    {
        if (strlen($markdown) <= self::LONG_TEXT) {
            return new HtmlString(self::convert($markdown));
        }

        $key = 'markdown:'.self::VERSION.':'.hash('sha256', $markdown);
        $html = Cache::get($key);

        if (! is_string($html)) {
            if ($until !== null && microtime(true) >= $until) {
                return new HtmlString('<p class="is-plain">'.e($markdown).'</p>');
            }

            $html = self::convert($markdown);
            Cache::put($key, $html, now()->addDay());
        }

        return new HtmlString($html);
    }

    private static function convert(string $markdown): string
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 50,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addEventListener(DocumentParsedEvent::class, self::makeSafe(...));

        return (new MarkdownConverter($environment))->convert($markdown)->getContent();
    }

    private static function makeSafe(DocumentParsedEvent $event): void
    {
        $nodes = iterator_to_array($event->getDocument()->iterator(), false);

        foreach ($nodes as $node) {
            if ($node instanceof Image) {
                self::replaceImage($node);
            } elseif ($node instanceof Link && (! self::isAllowed($node->getUrl()) || self::isInsideLink($node))) {
                self::unwrap($node);
            }
        }
    }

    /**
     * Loading an image tells its server who is reading, so it becomes a link.
     */
    private static function replaceImage(Image $image): void
    {
        if (! self::isAllowed($image->getUrl()) || self::isInsideLink($image)) {
            self::unwrap($image);

            return;
        }

        $link = new Link($image->getUrl(), $image->hasChildren() ? null : $image->getUrl());
        $link->replaceChildren([...$image->children(), ...$link->children()]);
        $image->replaceWith($link);
    }

    private static function isAllowed(string $url): bool
    {
        return preg_match('~^(https?://|mailto:)~i', $url) === 1;
    }

    private static function isInsideLink(Node $node): bool
    {
        while (($node = $node->parent()) !== null) {
            if ($node instanceof Link) {
                return true;
            }
        }

        return false;
    }

    private static function unwrap(Node $node): void
    {
        foreach ($node->children() as $child) {
            $node->insertBefore($child);
        }

        $node->detach();
    }
}
