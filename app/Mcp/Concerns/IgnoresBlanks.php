<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use Laravel\Mcp\Request;

trait IgnoresBlanks
{
    /**
     * Takes "" as not given, because agents send it for arguments they don't use. Call it
     * before validating: Laravel checks a blank text against few rules, so it gets through.
     */
    protected function ignoreBlanks(Request $request, string ...$arguments): void
    {
        foreach ($arguments as $argument) {
            if (blank($request->get($argument)) && is_string($request->get($argument))) {
                $request->merge([$argument => null]);
            }
        }
    }
}
