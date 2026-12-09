<?php

namespace Tests\Feature;

use App\Http\Controllers\SyncController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The GBIF enrich step works through an expedition's specimens 300 at a time. Its
 * answers say how many were looked at and how many are left, so the sync log shows
 * progress rather than a run of identical lines.
 */
class SyncEnrichProgressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['sync.token' => null]);

        Schema::create('expeditions', function ($t) {
            $t->increments('id');
            foreach (['wikidata_qid', 'label'] as $c) $t->string($c)->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('specimens', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('person_id')->nullable();
            $t->string('gbif_id', 20)->nullable()->unique();
            foreach (['dataset_key', 'occurrence_id', 'scientific_name', 'family', 'kingdom', 'type_status', 'recorded_by',
                'identified_by', 'institution_code', 'collection_code', 'catalog_number', 'country', 'country_code',
                'coord_source', 'coord_status', 'image', 'locality', 'verbatim_locality', 'higher_geography',
                'state_province', 'county', 'municipality'] as $c) {
                $t->text($c)->nullable();
            }
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lon', 10, 7)->nullable();
            $t->unsignedInteger('coord_uncertainty_m')->nullable();
            $t->timestamp('gbif_synced_at')->nullable();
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

        DB::table('expeditions')->insert(['id' => 7, 'wikidata_qid' => 'Q1', 'label' => 'Test']);
    }

    private function specimens(int $n): void
    {
        $rows = [];
        for ($i = 1; $i <= $n; $i++) $rows[] = ['gbif_id' => (string) (5000 + $i), 'image' => null, 'locality' => null];
        foreach (array_chunk($rows, 100) as $chunk) DB::table('specimens')->insert($chunk);

        foreach (DB::table('specimens')->pluck('id') as $id) {
            DB::table('expedition_occurrences')->insert(['expedition_id' => 7, 'specimen_id' => $id]);
        }
    }

    private function step(): array
    {
        $r = app(SyncController::class)->syncExpeditionGbifEnrich(Request::create('/', 'GET'), 7);

        return json_decode($r->getContent(), true);
    }

    public function test_each_batch_says_how_many_were_checked_and_how_many_are_left(): void
    {
        $this->specimens(350);
        // GBIF gives every specimen an image and a locality, so each one counts as updated
        Http::fake(['api.gbif.org/v1/occurrence/*' => fn() => Http::response([
            'key' => 1, 'media' => [['identifier' => 'https://example.org/i.jpg']], 'locality' => 'Somewhere',
            'scientificName' => 'Species x', 'institutionCode' => 'ZMH',
        ], 200)]);

        $first = $this->step();

        $this->assertSame(300, $first['checked']);
        $this->assertSame(300, $first['updated']);
        $this->assertSame(50, $first['remaining']);
        $this->assertStringContainsString('/gbif-enrich', $first['next'], 'calls itself again');

        $last = $this->step();

        $this->assertSame(50, $last['checked']);
        $this->assertSame(0, $last['remaining']);
        $this->assertStringNotContainsString('/gbif-enrich', $last['next'], 'moves on to the next step');
    }

    public function test_batches_where_gbif_has_nothing_new_still_report_what_was_checked(): void
    {
        $this->specimens(40);
        // the record has no image and no locality either: nothing to update
        Http::fake(['api.gbif.org/v1/occurrence/*' => Http::response(['key' => 1], 200)]);

        $r = $this->step();

        $this->assertSame(40, $r['checked']);
        $this->assertSame(0, $r['updated']);
        $this->assertSame(0, $r['remaining']);
    }
}
