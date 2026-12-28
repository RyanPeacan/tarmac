<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Models\Card;
use Closure;

/**
 * What ToolRulesTest needs to know to check the rules that every tool on /mcp follows.
 */
final readonly class ToolCase
{
    /**
     * @param  Closure(Card): array<string, mixed>  $arguments  Arguments that work on the card.
     * @param  Closure(Card, array<string, mixed>): bool  $worked  Whether it worked, from the card afterwards and the answer.
     * @param  array<string, mixed>|null  $wrong  Arguments to replace, so it can't work. Null for a tool without arguments.
     * @param  string|null  $complaint  Part of what the caller is told about them.
     * @param  bool  $isOnlyForHolder  Whether it is refused while another agent holds the card.
     * @param  Closure(Card): mixed|null  $prepare
     */
    public function __construct(
        public Closure $arguments,
        public Closure $worked,
        public ?array $wrong,
        public ?string $complaint,
        public bool $changes,
        public bool $isOnlyForHolder = false,
        public ?Closure $prepare = null,
    ) {}
}
