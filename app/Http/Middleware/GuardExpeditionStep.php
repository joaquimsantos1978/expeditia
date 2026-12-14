<?php

namespace App\Http\Middleware;

use App\Services\SyncGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the sync steps of one expedition (/sync/expedition/{id}/...) one at a time.
 * See SyncGuard.
 */
class GuardExpeditionStep
{
    public function __construct(private SyncGuard $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        // The steps check the token themselves, but only after this has run, and a
        // caller without it must not be able to hold an expedition's lock.
        $validToken = config('sync.token');
        if ($validToken && $request->token !== $validToken) {
            abort(403, 'Invalid sync token.');
        }

        $id     = (int) $request->route('id');
        $byCron = $request->boolean('cron');

        // Someone is watching this sync run: the cron takes over only if they stop
        if ($byCron && $this->guard->drivenByPanel($id)) {
            return response()->json([
                'status'      => 'busy',
                'kind'        => 'panel_driving',
                'message'     => 'This expedition is being synced from a browser.',
                'retry_after' => SyncGuard::ACTIVE_WINDOW,
            ], 409);
        }

        $token = $this->guard->acquireStep($id);

        if ($token === null) {
            return response()->json([
                'status'      => 'busy',
                'kind'        => 'step_busy',
                'message'     => 'Another sync request for this expedition is still running — waiting for it to finish.',
                'retry_after' => 5,
            ], 409);
        }

        try {
            $this->guard->markActive($id, $byCron ? SyncGuard::CRON : SyncGuard::PANEL);

            return $next($request);
        } finally {
            $this->guard->releaseStep($id, $token);
        }
    }
}
