<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Mcp\Servers\TarmacServer;
use App\Mcp\Tools\WhoAmI;

class ChangingServer extends TarmacServer
{
    protected array $tools = [WhoAmI::class, RenameCardTool::class];
}
