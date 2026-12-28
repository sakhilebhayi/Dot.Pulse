<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Changes to the same thing, one after the other. SQLite lets one writer in at a time; MariaDB lets them all in, so
 * whoever reads a row, decides and then writes has to hold that row first. Take the turn before anything else inside
 * the change: two writers who take the same rows in a different order block each other.
 */
class TakeTurns
{
    /**
     * Runs $change in a transaction that holds $row. $row itself is not read again: refresh() it inside $change when
     * the decision depends on it. $change may run more than once, so nothing that cannot be undone belongs in it.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function on(Model $row, Closure $change): mixed
    {
        return DB::transaction(function () use ($row, $change) {
            $row->newQueryWithoutScopes()->whereKey($row->getKey())->lockForUpdate()->value($row->getKeyName());

            return $change();
        }, 5);
    }

    /**
     * Runs $change again when someone else took the same unique value a moment earlier.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function withFreshValue(Closure $change): mixed
    {
        return retry(10, $change, 0, fn ($e) => $e instanceof UniqueConstraintViolationException);
    }
}
