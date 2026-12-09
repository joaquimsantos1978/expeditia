<?php

namespace Tests\Feature;

use App\Http\Controllers\SyncController;
use App\Models\Expedition;
use App\Models\MapItem;
use App\Services\MapBuilderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The expedition page reads points and map items while a sync is still running.
 * A sync used to wipe them at its start and only rebuild at its end, so the page
 * showed an empty expedition for minutes. They are now replaced in one go, at the end.
 */
class SyncKeepsPageVisibleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['sync.token' => null]);
        Expedition::forgetParticipationDatesSupport();

        Schema::create('expeditions', function ($t) {
            $t->increments('id');
            foreach (['wikidata_qid', 'label', 'start_time', 'end_time'] as $c) $t->string($c)->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamp('retired_at')->nullable();
            $t->timestamps();
        });
        Schema::create('people', function ($t) {
            $t->increments('id');
            $t->string('wikidata_qid')->nullable();
            $t->string('bionomia_synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('expedition_people', function ($t) {
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('person_id');
        });
        Schema::create('points', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->string('wikidata_qid')->nullable();
            $t->string('type')->default('via');
            foreach (['name', 'description', 'image', 'start_time', 'end_time', 'point_in_time'] as $c) $t->text($c)->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lon', 10, 7)->nullable();
            $t->unsignedInteger('order')->nullable();
            $t->timestamps();
        });
        Schema::create('map_items', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('order');
            $t->string('type');
            $t->unsignedInteger('source_id');
            foreach (['date_label', 'name', 'description', 'image'] as $c) $t->text($c)->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lon', 10, 7)->nullable();
            $t->timestamps();
        });
        Schema::create('specimens', function ($t) {
            $t->increments('id');
            $t->string('gbif_id')->nullable();
            foreach (['dataset_key', 'occurrence_id', 'scientific_name', 'recorded_by', 'institution_code', 'collection_code',
                'catalog_number', 'event_date', 'image', 'gbif_url', 'coord_source'] as $c) {
                $t->text($c)->nullable();
            }
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lon', 10, 7)->nullable();
            $t->timestamps();
        });
        Schema::create('expedition_occurrences', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('specimen_id');
            $t->unsignedInteger('person_id')->nullable();
        });
        Schema::create('sync_state', function ($t) {
            $t->string('key', 64)->primary();
            $t->text('value')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        DB::table('expeditions')->insert(['id' => 7, 'wikidata_qid' => 'Q1', 'label' => 'Test', 'synced_at' => now()]);
    }

    protected function tearDown(): void
    {
        MapItem::flushEventListeners();
        parent::tearDown();
    }

    private function oldPage(): void
    {
        DB::table('points')->insert(['expedition_id' => 7, 'wikidata_qid' => 'Q999', 'name' => 'Old port', 'lat' => 1, 'lon' => 1]);
        DB::table('map_items')->insert(['expedition_id' => 7, 'order' => 1, 'type' => 'point', 'source_id' => 1, 'name' => 'Old port', 'lat' => 1, 'lon' => 1]);
        DB::table('map_items')->insert(['expedition_id' => 7, 'order' => 2, 'type' => 'specimen', 'source_id' => 5, 'name' => 'Old species']);
    }

    // ── A full resync ────────────────────────────────────────────────────────

    public function test_a_full_resync_leaves_the_page_as_it_was_until_the_new_data_is_ready(): void
    {
        $this->oldPage();
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => 5]);

        app(SyncController::class)->resyncExpedition(Request::create('/', 'GET'), 'Q1');

        $this->assertSame(1, DB::table('points')->where('expedition_id', 7)->count(), 'points are still there');
        $this->assertSame(2, DB::table('map_items')->where('expedition_id', 7)->count(), 'map items are still there');
        // what a resync does start over: the links, rebuilt as the specimens are re-linked
        $this->assertSame(0, DB::table('expedition_occurrences')->where('expedition_id', 7)->count());
        $this->assertNull(DB::table('expeditions')->where('id', 7)->value('synced_at'));
        $this->assertNotNull(DB::table('sync_state')->where('key', 'single_expedition_7')->value('value'));
    }

    // ── The points step ──────────────────────────────────────────────────────

    private function itinerary(array $qids): void
    {
        DB::table('sync_state')->insert(['key' => 'itinerary_7', 'value' => json_encode(array_map(
            fn($q) => ['qid' => $q, 'type' => 'via', 'point_in_time' => '1905-05-01', 'start_time' => null, 'end_time' => null], $qids))]);
    }

    private function fakePlaces(): void
    {
        Http::fake(['wikidata.org/w/api.php*' => fn($r) => Http::response(['entities' => collect(explode('|', $r['ids']))->mapWithKeys(fn($q) => [$q => [
            'id' => $q, 'labels' => ['en' => ['value' => "New $q"]], 'descriptions' => ['en' => ['value' => 'a place']],
            'claims' => ['P625' => [['mainsnak' => ['datavalue' => ['value' => ['latitude' => 10, 'longitude' => 20]]]]]],
        ]])->all()], 200)]);
    }

    private function pointsStep(): array
    {
        $r = app(SyncController::class)->syncExpeditionPoints(Request::create('/', 'GET'), 7);

        return [$r->getStatusCode(), json_decode($r->getContent(), true)];
    }

    public function test_the_points_step_swaps_the_old_itinerary_for_the_new_one(): void
    {
        $this->oldPage();
        $this->itinerary(['Q10', 'Q11']);
        $this->fakePlaces();

        [$status, $json] = $this->pointsStep();

        $this->assertSame(200, $status);
        $this->assertSame(2, $json['points']);
        $this->assertSame(['New Q10', 'New Q11'], DB::table('points')->where('expedition_id', 7)->orderBy('id')->pluck('name')->all());
    }

    public function test_the_old_points_stay_if_wikidata_cannot_be_reached(): void
    {
        $this->oldPage();
        $this->itinerary(['Q10']);
        Http::fake(['wikidata.org/w/api.php*' => Http::response('', 503)]);

        [$status] = $this->pointsStep();

        $this->assertSame(503, $status);
        $this->assertSame(['Old port'], DB::table('points')->where('expedition_id', 7)->pluck('name')->all());
    }

    public function test_points_wikidata_no_longer_lists_are_removed(): void
    {
        $this->oldPage();
        DB::table('sync_state')->insert(['key' => 'itinerary_7', 'value' => '[]']);

        [$status, $json] = $this->pointsStep();

        $this->assertSame(200, $status);
        $this->assertSame(0, $json['points']);
        $this->assertSame(0, DB::table('points')->where('expedition_id', 7)->count());
    }

    // ── The map rebuild ──────────────────────────────────────────────────────

    public function test_the_map_is_replaced_as_a_whole(): void
    {
        $this->oldPage();
        $id = DB::table('specimens')->insertGetId(['gbif_id' => '1', 'scientific_name' => 'New species', 'event_date' => '1905-05-01']);
        DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => $id]);

        app(MapBuilderService::class)->build(Expedition::find(7));

        // the new specimen and the expedition's itinerary point (still in `points`); the stale specimen item is gone
        $this->assertSame(['New species', 'Old port'], DB::table('map_items')->where('expedition_id', 7)->orderBy('order')->pluck('name')->all());
    }

    public function test_a_failure_while_rebuilding_the_map_keeps_the_old_one(): void
    {
        $this->oldPage();
        foreach (['A', 'B', 'C'] as $i => $name) {
            $id = DB::table('specimens')->insertGetId(['gbif_id' => (string) $i, 'scientific_name' => $name, 'event_date' => '1905-05-0' . ($i + 1)]);
            DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => $id]);
        }
        $created = 0;
        MapItem::creating(function () use (&$created) {
            if (++$created === 2) throw new \RuntimeException('boom half way through');
        });

        try {
            app(MapBuilderService::class)->build(Expedition::find(7));
            $this->fail('the failure should have propagated');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom half way through', $e->getMessage());
        }

        $this->assertSame(['Old port', 'Old species'], DB::table('map_items')->where('expedition_id', 7)->orderBy('order')->pluck('name')->all(),
            'nothing was half-replaced');
    }
}
