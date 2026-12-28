<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Support\Str;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

/**
 * Leaves invisible characters out of an app's name, which could disguise it on the approval page.
 */
class RegisterAppController extends OAuthRegisterController
{
    protected function resolveClientName(array $validated): string
    {
        $name = parent::resolveClientName($validated);

        return Str::squish((string) preg_replace('/\p{C}/u', '', Str::squish($name))) ?: 'MCP Client';
    }
}
