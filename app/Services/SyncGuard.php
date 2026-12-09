<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps two syncs of the same expedition from stepping on each other.
 *
 * A sync is a chain of HTTP requests, driven by the browser panel or by the cron, and
 * all of them share the cursors in `sync_state`. Two things go wrong when chains overlap:
 *
 *  - Two steps running at the same instant overwrite each other's cursors, repeat each
 *    other's batches and can collide creating the same specimen link. The STEP LOCK
 *    stops that: a step holds it for the length of its request, and a second request
 *    for the same expedition is told to wait.
 *
 *  - A second "Sync" clicked while one is under way wipes what the first has linked and
 *    resets its cursors. Every step records that the expedition is ACTIVE, and the
 *    start of a sync is refused while it is, until the sync finishes (the last step
 *    clears it) or goes quiet for ACTIVE_WINDOW seconds.
 *
 * Both live in `sync_state`, so nothing else is needed on the host. The lock is taken
 * with an INSERT on the table's primary key (only one request can create the row) and
 * an expired one is taken over with a compare-and-swap UPDATE, so it is atomic on MySQL
 * and sqlite alike. Locks expire by themselves: a request that dies never blocks the
 * expedition for longer than STEP_TTL.
 */
class SyncGuard
{
    /** A step runs for about a minute at most; this covers one that crashed. */
    public const STEP_TTL = 120;

    /** How long an expedition counts as being synced after its last step. */
    public const ACTIVE_WINDOW = 120;

    private const LOCK_KEY   = 'sync_lock_';
    private const ACTIVE_KEY = 'sync_active_';

    /**
     * Take the step lock. Returns a token to give back to releaseStep(), or null when
     * another request holds it.
     */
    public function acquireStep(int $expeditionId): ?string
    {
        $key   = self::LOCK_KEY . $expeditionId;
        $token = Str::random(12);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $now  = time();
            $mine = ($now + self::STEP_TTL) . '|' . $token;

            try {
                DB::table('sync_state')->insert(['key' => $key, 'value' => $mine]);
                return $token;
            } catch (QueryException $e) {
                if ((string) $e->getCode() !== '23000') throw $e; // not "row already exists"
            }

            $held = DB::table('sync_state')->where('key', $key)->value('value');
            if ($held === null) continue;                          // released just now: try again
            if ((int) explode('|', $held)[0] > $now) return null;  // still held

            // Expired. Take it over — only if nobody else has in the meantime.
            $won = DB::table('sync_state')->where('key', $key)->where('value', $held)->update(['value' => $mine]);
            return $won === 1 ? $token : null;
        }

        return null;
    }

    public function releaseStep(int $expeditionId, string $token): void
    {
        // Only our own lock: if it expired and someone else took it, leave theirs alone
        DB::table('sync_state')
            ->where('key', self::LOCK_KEY . $expeditionId)
            ->where('value', 'like', '%|' . $token)
            ->delete();
    }

    public function markActive(int $expeditionId): void
    {
        DB::table('sync_state')->updateOrInsert(['key' => self::ACTIVE_KEY . $expeditionId], ['value' => (string) time()]);
    }

    public function clearActive(int $expeditionId): void
    {
        DB::table('sync_state')->where('key', self::ACTIVE_KEY . $expeditionId)->delete();
    }

    /** Seconds since the expedition's last sync step, or null when no sync is under way. */
    public function secondsSinceActivity(int $expeditionId): ?int
    {
        $last = DB::table('sync_state')->where('key', self::ACTIVE_KEY . $expeditionId)->value('value');
        if ($last === null) return null;

        $age = max(0, time() - (int) $last);

        return $age < self::ACTIVE_WINDOW ? $age : null;
    }
}
