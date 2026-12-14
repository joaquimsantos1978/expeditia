<?php

namespace Tests\Feature;

use App\Http\Controllers\SyncController;
use App\Services\SyncGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Two syncs of the same expedition must not run over each other: one step at a time
 * per expedition, and no new sync started while one is under way.
 */
class SyncGuardTest extends TestCase
{
    private SyncGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        config(['sync.token' => null]);
        // the .env APP_URL points into a sub-folder (a local XAMPP path), which breaks routing here
        URL::forceRootUrl('http://localhost');

        Schema::create('sync_state', function ($t) {
            $t->string('key', 64)->primary();
            $t->text('value')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('expeditions', function ($t) {
            $t->increments('id');
            foreach (['wikidata_qid', 'label'] as $c) $t->string($c)->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamp('retired_at')->nullable();
            $t->timestamps();
        });
        Schema::create('people', function ($t) {
            $t->increments('id');
            $t->string('bionomia_synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('expedition_people', function ($t) {
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('person_id');
        });
        Schema::create('expedition_occurrences', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('specimen_id');
            $t->unsignedInteger('person_id')->nullable();
        });

        DB::table('expeditions')->insert(['id' => 7, 'wikidata_qid' => 'Q1', 'label' => 'Test', 'synced_at' => now()]);

        $this->guard = app(SyncGuard::class);
    }

    // ── The step lock ────────────────────────────────────────────────────────

    public function test_only_one_step_per_expedition_at_a_time(): void
    {
        $first = $this->guard->acquireStep(7);

        $this->assertNotNull($first);
        $this->assertNull($this->guard->acquireStep(7), 'a second request is turned away');
        $this->assertNotNull($this->guard->acquireStep(8), 'another expedition is not affected');
    }

    public function test_the_lock_can_be_taken_again_once_released(): void
    {
        $token = $this->guard->acquireStep(7);
        $this->guard->releaseStep(7, $token);

        $this->assertNotNull($this->guard->acquireStep(7));
    }

    public function test_a_lock_that_expired_is_taken_over(): void
    {
        // a step that died long ago left its lock behind
        DB::table('sync_state')->insert(['key' => 'sync_lock_7', 'value' => (time() - 10) . '|deadbeef']);

        $this->assertNotNull($this->guard->acquireStep(7));
    }

    public function test_a_lock_that_has_not_expired_is_respected(): void
    {
        DB::table('sync_state')->insert(['key' => 'sync_lock_7', 'value' => (time() + 60) . '|someoneelse']);

        $this->assertNull($this->guard->acquireStep(7));
    }

    public function test_releasing_does_not_free_a_lock_someone_else_now_holds(): void
    {
        $mine = $this->guard->acquireStep(7);
        // mine expired, and another request took it over
        DB::table('sync_state')->where('key', 'sync_lock_7')->update(['value' => (time() + 60) . '|theirs']);

        $this->guard->releaseStep(7, $mine);

        $this->assertNull($this->guard->acquireStep(7), 'their lock is still there');
    }

    // ── The step routes ──────────────────────────────────────────────────────

    public function test_a_step_is_turned_away_with_409_while_another_is_running(): void
    {
        $this->guard->acquireStep(7);

        $response = $this->getJson('/sync/expedition/7/gbif-enrich');

        $response->assertStatus(409)->assertJson(['status' => 'busy', 'kind' => 'step_busy']);
    }

    public function test_the_lock_is_released_after_a_step_even_when_it_fails(): void
    {
        // expedition 999 does not exist: the step throws
        $this->getJson('/sync/expedition/999/gbif-enrich')->assertStatus(404);

        $this->assertNotNull($this->guard->acquireStep(999), 'not left locked by the failed step');
    }

    public function test_a_step_marks_the_expedition_as_being_synced(): void
    {
        $this->assertNull($this->guard->secondsSinceActivity(999));

        $this->getJson('/sync/expedition/999/gbif-enrich');

        $this->assertNotNull($this->guard->secondsSinceActivity(999));
    }

    public function test_a_caller_without_the_token_cannot_take_the_lock(): void
    {
        config(['sync.token' => 'secret']);

        $this->getJson('/sync/expedition/7/gbif-enrich')->assertStatus(403);

        $this->assertNotNull($this->guard->acquireStep(7), 'the refused request did not lock it');
    }

    // ── The cron and the browser panel ───────────────────────────────────────

    public function test_the_cron_keeps_off_an_expedition_the_panel_is_syncing(): void
    {
        $this->guard->markActive(7);

        $this->getJson('/sync/expedition/7/gbif-enrich?cron=1')
            ->assertStatus(409)->assertJson(['status' => 'busy', 'kind' => 'panel_driving']);

        $this->assertNotNull($this->guard->acquireStep(7), 'and it did not take the lock');
    }

    public function test_the_cron_takes_over_once_the_panel_goes_quiet(): void
    {
        DB::table('sync_state')->insert(['key' => 'sync_active_999', 'value' => (time() - SyncGuard::ACTIVE_WINDOW - 5) . '|panel']);

        // 404 = the step ran (there is no expedition 999)
        $this->getJson('/sync/expedition/999/gbif-enrich?cron=1')->assertStatus(404);
    }

    public function test_the_cron_carries_on_with_its_own_sync_and_never_turns_the_panel_away(): void
    {
        $this->getJson('/sync/expedition/999/gbif-enrich?cron=1')->assertStatus(404);
        $this->assertFalse($this->guard->drivenByPanel(999));
        $this->getJson('/sync/expedition/999/gbif-enrich?cron=1')->assertStatus(404);
        $this->getJson('/sync/expedition/999/gbif-enrich')->assertStatus(404);
        $this->assertTrue($this->guard->drivenByPanel(999));
    }

    public function test_the_cron_says_who_it_is_on_every_step(): void
    {
        Http::fake(['*' => Http::response(['status' => 'done'])]);
        DB::table('sync_state')->insert(['key' => 'sync_next_url', 'value' => 'http://localhost/sync/expedition/7/meta']);

        app(SyncController::class)->cronSync(Request::create('/', 'GET', ['token' => 't']));

        Http::assertSent(fn($request) => str_contains($request->url(), '/sync/expedition/7/meta?') && str_contains($request->url(), 'cron=1'));
    }

    public function test_a_finished_sync_is_not_left_queued_for_the_cron(): void
    {
        DB::table('sync_state')->insert(['key' => 'sync_next_url', 'value' => 'http://localhost/sync/expedition/71/meta']);

        $this->guard->forgetCronHandover(7);
        $this->assertSame(1, DB::table('sync_state')->where('key', 'sync_next_url')->count(), 'another expedition stays queued');

        $this->guard->forgetCronHandover(71);
        $this->assertSame(0, DB::table('sync_state')->where('key', 'sync_next_url')->count());
    }

    public function test_a_browser_takes_over_from_the_cron_at_the_end_of_its_step(): void
    {
        // the cron is in the middle of a step
        $cronStep = $this->guard->acquireStep(7);
        $this->guard->markActive(7, SyncGuard::CRON);

        $response = $this->resync();
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('step_busy', json_decode($response->getContent(), true)['kind'], 'the panel will ask again');

        // the step ends: the cron's next one is turned away, so the lock stays free
        $this->guard->releaseStep(7, $cronStep);
        $this->getJson('/sync/expedition/7/gbif-enrich?cron=1')->assertStatus(409)->assertJson(['kind' => 'panel_driving']);

        $this->assertSame(200, $this->resync()->getStatusCode());
        $this->assertSame(SyncGuard::PANEL, $this->guard->activeDriver(7));
    }

    public function test_a_browser_can_start_a_sync_between_two_steps_of_the_cron(): void
    {
        $this->guard->markActive(7, SyncGuard::CRON);

        $this->assertSame(200, $this->resync()->getStatusCode());
        $this->assertSame(409, $this->resync()->getStatusCode(), 'and from then on it is a browser sync');
    }

    // ── Starting a sync ──────────────────────────────────────────────────────

    private function resync()
    {
        return app(SyncController::class)->resyncExpedition(Request::create('/', 'GET'), 'Q1');
    }

    public function test_a_sync_cannot_be_started_while_one_is_under_way(): void
    {
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => 5]);
        $this->guard->markActive(7);

        $response = $this->resync();
        $json = json_decode($response->getContent(), true);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('already_running', $json['kind']);
        $this->assertSame(1, DB::table('expedition_occurrences')->where('expedition_id', 7)->count(), 'nothing was wiped');
        $this->assertNotNull(DB::table('expeditions')->where('id', 7)->value('synced_at'), 'and the expedition is still marked as synced');
    }

    public function test_a_sync_cannot_be_started_while_a_step_is_running(): void
    {
        $this->guard->acquireStep(7);
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => 5]);

        $response = $this->resync();

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(1, DB::table('expedition_occurrences')->where('expedition_id', 7)->count());
    }

    public function test_a_sync_starts_when_nothing_is_running_and_counts_as_under_way_from_then_on(): void
    {
        $response = $this->resync();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($this->guard->secondsSinceActivity(7));
        $this->assertNotNull($this->guard->acquireStep(7), 'the start released its lock');

        // ...so a second click right after is refused
        $this->assertSame(409, $this->resync()->getStatusCode());
    }

    public function test_a_sync_that_went_quiet_no_longer_blocks_a_new_one(): void
    {
        DB::table('sync_state')->insert(['key' => 'sync_active_7', 'value' => (string) (time() - SyncGuard::ACTIVE_WINDOW - 5)]);

        $this->assertNull($this->guard->secondsSinceActivity(7));
        $this->assertSame(200, $this->resync()->getStatusCode());
    }

    public function test_a_finished_sync_clears_the_marker(): void
    {
        $this->guard->markActive(7);
        $this->guard->clearActive(7);

        $this->assertNull($this->guard->secondsSinceActivity(7));
    }
}
