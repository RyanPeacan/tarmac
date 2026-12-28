<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Attachments\FileStore;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

class DeleteStoredFiles implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200, 21600];

    /**
     * @param  array<string>  $paths
     */
    public function __construct(public array $paths) {}

    public function handle(FileStore $files): void
    {
        $files->delete($this->paths);
    }
}
