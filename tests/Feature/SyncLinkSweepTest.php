<?php

namespace Tests\Feature;

use App\Http\Controllers\SyncController;
use App\Models\Expedition;
use App\Models\Specimen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A full resync used to empty the expedition's specimen links at the start, so the
 * counts on the person and institution pages dropped for the whole run. With the
 * `seen_at` column it keeps them, stamps the ones it confirms, and deletes the rest at
 * the end ("mark and sweep"). Without the column it behaves as before.
 */
class SyncLinkSweepTest extends TestCase
{
    private function tables(bool $withSeenAt): void
    {
        config(['sync.token' => null]);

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
        Schema::create('specimens', function ($t) use ($withSeenAt) {
            $t->increments('id');
            $t->unsignedInteger('person_id')->nullable();
            $t->string('gbif_id')->nullable();
            $t->timestamps();
        });
        Schema::create('expedition_occurrences', function ($t) use ($withSeenAt) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('specimen_id');
            $t->unsignedInteger('person_id')->nullable();
            if ($withSeenAt) $t->timestamp('seen_at')->nullable();
            $t->unique(['expedition_id', 'specimen_id']);
        });
        Schema::create('sync_state', function ($t) {
            $t->string('key', 64)->primary();
            $t->text('value')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        DB::table('expeditions')->insert([
            ['id' => 7, 'wikidata_qid' => 'Q1', 'label' => 'Test', 'synced_at' => now()],
            ['id' => 8, 'wikidata_qid' => 'Q2', 'label' => 'Other', 'synced_at' => now()],
        ]);
        foreach ([1, 2, 3, 4] as $i) DB::table('specimens')->insert(['id' => $i, 'gbif_id' => (string) (100 + $i)]);
    }

    private function resync(): void
    {
        $r = app(SyncController::class)->resyncExpedition(Request::create('/', 'GET'), 'Q1');
        $this->assertSame(200, $r->getStatusCode());
    }

    /** Link a specimen the way the sync steps do. */
    private function link(int $specimenId, int $expeditionId = 7): void
    {
        $controller = app(SyncController::class);
        $method = new \ReflectionMethod($controller, 'linkSpecimenToExpedition');
        $method->invoke($controller, Specimen::find($specimenId), Expedition::find($expeditionId));
    }

    private function sweep(): void
    {
        $controller = app(SyncController::class);
        $method = new \ReflectionMethod($controller, 'sweepStaleLinks');
        $method->invoke($controller, Expedition::find(7));
    }

    private function linked(int $expeditionId = 7): array
    {
        return DB::table('expedition_occurrences')->where('expedition_id', $expeditionId)->orderBy('specimen_id')->pluck('specimen_id')->all();
    }

    // ── With the column ──────────────────────────────────────────────────────

    public function test_a_resync_keeps_the_links_while_it_runs(): void
    {
        $this->tables(true);
        foreach ([1, 2, 3] as $i) DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => $i]);

        $this->resync();

        $this->assertSame([1, 2, 3], $this->linked(), 'the counts do not drop');
        $this->assertNotNull(DB::table('sync_state')->where('key', 'links_sweep_7')->value('value'), 'it remembers when it started');
    }

    public function test_the_links_a_resync_confirms_survive_and_the_rest_are_swept(): void
    {
        $this->tables(true);
        // 1 and 2 were linked by an earlier sync, and so was 3 (which no longer applies)
        foreach ([1, 2, 3] as $i) DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => $i, 'seen_at' => now()->subDay()]);
        // another expedition's link to the same specimen must be left alone
        DB::table('expedition_occurrences')->insert(['expedition_id' => 8, 'specimen_id' => 3, 'seen_at' => now()->subDay()]);

        $this->resync();
        sleep(1); // the stamp has second precision: make sure "after the start" is visible
        $this->link(1);     // already linked: confirmed
        $this->link(4);     // new: created and confirmed
        $this->sweep();     // (2 and 3 were not confirmed)

        $this->assertSame([1, 4], $this->linked());
        $this->assertSame([3], $this->linked(8), 'other expeditions are untouched');
        $this->assertNull(DB::table('sync_state')->where('key', 'links_sweep_7')->value('value'), 'and it is done with the marker');
    }

    public function test_links_from_before_the_column_existed_are_swept_unless_confirmed(): void
    {
        $this->tables(true);
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => 1]); // seen_at null
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => 2]);

        $this->resync();
        sleep(1);
        $this->link(2);
        $this->sweep();

        $this->assertSame([2], $this->linked());
    }

    public function test_linking_stamps_new_and_existing_links(): void
    {
        $this->tables(true);
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => 1, 'seen_at' => '2020-01-01 00:00:00']);

        $this->link(1);
        $this->link(2);

        foreach ([1, 2] as $i) {
            $seen = DB::table('expedition_occurrences')->where('specimen_id', $i)->value('seen_at');
            $this->assertGreaterThan('2024-01-01', $seen, "specimen $i was stamped");
        }
        $this->assertSame(2, DB::table('expedition_occurrences')->where('expedition_id', 7)->count(), 'no duplicate link');
    }

    public function test_nothing_is_swept_when_no_resync_started_one(): void
    {
        $this->tables(true);
        // the ordinary chain (cron) never removed links, and still does not
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => 1]);

        $this->sweep();

        $this->assertSame([1], $this->linked());
    }

    // ── Without the column (not added on the host yet) ───────────────────────

    public function test_without_the_column_a_resync_still_clears_the_links_first(): void
    {
        $this->tables(false);
        foreach ([1, 2] as $i) DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => $i]);
        DB::table('expedition_occurrences')->insert(['expedition_id' => 8, 'specimen_id' => 1]);

        $this->resync();

        $this->assertSame([], $this->linked());
        $this->assertSame([1], $this->linked(8));
        $this->assertNull(DB::table('sync_state')->where('key', 'links_sweep_7')->value('value'));
    }

    public function test_without_the_column_linking_and_sweeping_still_work(): void
    {
        $this->tables(false);

        $this->link(1);
        $this->link(1);
        $this->sweep();

        $this->assertSame([1], $this->linked());
    }

    // ── A person Bionomia could not be reached for ───────────────────────────

    public function test_a_bionomia_failure_does_not_cost_that_person_their_links(): void
    {
        $this->tables(true);
        Expedition::forgetParticipationDatesSupport();
        Schema::table('people', function ($t) {
            $t->string('wikidata_qid')->nullable();
            $t->string('bionomia_id')->nullable();
        });
        Schema::table('expeditions', function ($t) {
            $t->string('start_time')->nullable();
            $t->string('end_time')->nullable();
        });
        Schema::table('specimens', fn($t) => $t->string('event_date')->nullable());

        DB::table('expeditions')->where('id', 7)->update(['start_time' => '1881-08-05', 'end_time' => '1881-08-24']);
        DB::table('people')->insert(['id' => 1, 'wikidata_qid' => 'Q50', 'bionomia_id' => 'Q50']);
        DB::table('expedition_people')->insert(['expedition_id' => 7, 'person_id' => 1]);

        // specimens stored by an earlier sync: 1 inside the expedition's dates, 2 outside
        DB::table('specimens')->where('id', 1)->update(['person_id' => 1, 'event_date' => '1881-08-10']);
        DB::table('specimens')->where('id', 2)->update(['person_id' => 1, 'event_date' => '1950-01-01']);
        foreach ([1, 2] as $i) DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => $i, 'seen_at' => now()->subDay()]);

        $this->resync();
        sleep(1);
        Http::fake(['bionomia.net/*' => Http::response('', 500)]);

        $controller = app(SyncController::class);
        $step = $controller->syncExpeditionBionomia(Request::create('/', 'GET'), 7);
        $this->assertSame('failed', json_decode($step->getContent(), true)['phase'], 'Bionomia could not be reached');
        $controller->syncExpeditionBionomia(Request::create('/', 'GET'), 7); // nobody left: the step ends
        $this->sweep();

        $this->assertSame([1], $this->linked(), 'the stored specimen inside the dates keeps its link; the one outside goes');
    }
}
