<?php

declare(strict_types=1);

use App\Http\Middleware\ThrottleFailedTokens;
use App\Mcp\Servers\TarmacServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', TarmacServer::class)->middleware([ThrottleFailedTokens::class, 'auth:mcp', 'throttle:mcp']);
