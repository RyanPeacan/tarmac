<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Apps\PurgeApps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tarmac:purge-apps')]
#[Description('Remove chat apps that nobody uses, and their old tokens')]
class PurgeAppsCommand extends Command
{
    public function handle(PurgeApps $purgeApps): int
    {
        $this->components->info("Apps removed: {$purgeApps->handle()}");

        return $this->call('passport:purge');
    }
}
