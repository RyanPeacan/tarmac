<?php

declare(strict_types=1);

namespace App\Actions\Board;

use App\Models\BoardList;
use Closure;
use Illuminate\Support\Facades\DB;

class BoardTransaction
{
    /**
     * Runs a change to lists, cards, webhooks or the archiving of projects while no other
     * one can. Read the records again inside it: they may have changed while waiting.
     *
     * Don't read from the database earlier in an outer transaction. MySQL would
     * keep showing what was there before the wait.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function run(Closure $change): mixed
    {
        return DB::transaction(function () use ($change): mixed {
            BoardList::query()->orderBy('id')->lockForUpdate()->pluck('id');

            return $change();
        });
    }
}
