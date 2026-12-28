<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\AdminAnswers;
use App\Mcp\AdminCaller;
use App\Mcp\AdminLookup;
use App\Mcp\Concerns\ChangesOnce;
use App\Mcp\Concerns\IgnoresBlanks;
use Closure;
use DomainException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * A tool on /mcp/admin. The policies decide what $caller->admin() may do.
 */
abstract class AdminTool extends Tool
{
    use ChangesOnce, IgnoresBlanks;

    public function __construct(
        protected AdminCaller $caller,
        protected AdminLookup $lookup,
        protected AdminAnswers $answers,
    ) {}

    /**
     * Makes the change, and tells the caller why when a rule refuses it.
     *
     * @param  Closure(): array<string, mixed>  $change  Answers with what the caller gets back.
     */
    protected function attempt(Closure $change): Response|ResponseFactory
    {
        try {
            return Response::structured($change());
        } catch (DomainException $refusal) {
            return Response::error($refusal->getMessage());
        }
    }
}
