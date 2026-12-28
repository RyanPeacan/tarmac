<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Shows "tarmac:doctor" that a queue worker is running.
 */
class AnswerDoctor implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $cacheKey) {}

    public function handle(): void
    {
        Cache::put($this->cacheKey, true, 60);
    }
}
