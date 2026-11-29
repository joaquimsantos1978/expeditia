<?php

namespace Tests\Feature;

use App\Models\Expedition;
use App\Models\MapItem;
use App\Models\Specimen;
use App\Services\MapBuilderService;
use App\Services\SpecimenMerger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * One occurrence published in two datasets is one specimen with two GBIF links.
 * Two physical objects must never be folded into one.
 */
class SpecimenMergeTest extends TestCase
{
    private const OCC = 'https://id.zmh-coll.de/collection_ZMH/541384/363467/932939';

    private int $key = 1000;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('expeditions', function ($t) {
            $t->increments('id');
            foreach (['wikidata_qid', 'label', 'description', 'start_time', 'end_time'] as $c) $t->string($c)->nullable();
            $t->timestamps();
        });
        Schema::create('points', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->timestamps();
        });
        Schema::create('specimens', function ($t) {
            $t->increments('id');
            $t->string('gbif_id')->unique();
            foreach (['dataset_key', 'occurrence_id', 'scientific_name', 'family', 'kingdom', 'type_status', 'recorded_by',
                'identified_by', 'institution_code', 'collection_code', 'catalog_number', 'event_date', 'year', 'locality',
                'verbatim_locality', 'higher_geography', 'state_province', 'county', 'municipality', 'country', 'country_code',
                'image', 'gbif_url', 'coord_source', 'coord_status', 'basis_of_record', 'date_identified', 'license'] as $c) {
                $t->text($c)->nullable();
            }
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lon', 10, 7)->nullable();
            $t->unsignedInteger('coord_uncertainty_m')->nullable();
            $t->timestamps();
        });
        Schema::create('expedition_occurrences', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('specimen_id');
            $t->unsignedInteger('person_id')->nullable();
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
    }

    private function specimen(array $attributes = []): Specimen
    {
        $s = new Specimen();
        $s->forceFill($attributes + ['gbif_id' => (string) ++$this->key, 'dataset_key' => 'ds-' . $this->key, 'occurrence_id' => self::OCC]);
        $s->save();

        return $s;
    }

    private function sizes(array $specimens): array
    {
        $sizes = array_map('count', app(SpecimenMerger::class)->group($specimens));
        sort($sizes);

        return $sizes;
    }

    // ── What counts as the same object ───────────────────────────────────────

    public function test_the_same_global_occurrence_id_in_two_datasets_is_one_object(): void
    {
        // The real shape: a sampling-event record (no catalogue data) and the collection record
        $sampling   = $this->specimen();
        $collection = $this->specimen(['institution_code' => 'ZMH', 'catalog_number' => 'ZMH-K-011712-al']);

        $groups = app(SpecimenMerger::class)->group([$sampling, $collection]);

        $this->assertCount(1, $groups);
        $this->assertSame($collection->id, $groups[0][0]->id, 'the record with catalogue data leads');
    }

    public function test_physical_duplicates_with_their_own_ids_stay_separate(): void
    {
        $this->assertSame([1, 1], $this->sizes([
            $this->specimen(['occurrence_id' => 'https://coicatalogue.uc.pt/specimen/COI00000001', 'catalog_number' => 'COI1']),
            $this->specimen(['occurrence_id' => 'https://data.kew.org/specimen/K000000001', 'catalog_number' => 'K1']),
        ]));
    }

    public function test_different_institutions_never_merge_even_with_the_same_id(): void
    {
        $this->assertSame([1, 1], $this->sizes([
            $this->specimen(['institution_code' => 'ZMH']),
            $this->specimen(['institution_code' => 'NHMD']),
        ]));
    }

    public function test_different_catalogue_numbers_never_merge(): void
    {
        $this->assertSame([1, 1], $this->sizes([
            $this->specimen(['institution_code' => 'ZMH', 'catalog_number' => 'A-1']),
            $this->specimen(['institution_code' => 'ZMH', 'catalog_number' => 'A-2']),
        ]));
    }

    public function test_codes_differing_only_in_case_or_spaces_do_not_count_as_different(): void
    {
        $this->assertSame([2], $this->sizes([
            $this->specimen(['institution_code' => 'ZMH ', 'catalog_number' => 'zmh-1']),
            $this->specimen(['institution_code' => 'zmh', 'catalog_number' => 'ZMH-1']),
        ]));
    }

    public function test_two_records_of_the_same_dataset_do_not_merge(): void
    {
        $this->assertSame([1, 1], $this->sizes([
            $this->specimen(['dataset_key' => 'same']),
            $this->specimen(['dataset_key' => 'same']),
        ]));
    }

    public function test_only_globally_unique_looking_identifiers_are_used(): void
    {
        $merger = app(SpecimenMerger::class);

        foreach ([self::OCC, 'urn:catalog:ZMH:K:123', 'e224adcb-c922-4191-9866-8d72b528493b'] as $id) {
            $this->assertTrue($merger->isGlobalIdentifier($id), $id);
        }
        // these repeat between unrelated collections
        foreach ([null, '', '1', '12345', 'ZMH-K-1', 'ZMH:K:123', 'COI00085498'] as $id) {
            $this->assertFalse($merger->isGlobalIdentifier($id), var_export($id, true));
        }
        $this->assertSame([1, 1], $this->sizes([
            $this->specimen(['occurrence_id' => '12345']),
            $this->specimen(['occurrence_id' => '12345']),
        ]));
    }

    public function test_a_record_that_contradicts_one_member_does_not_join_through_another(): void
    {
        // sampling record (blank) fits both; the two collection records contradict each other
        $this->assertSame([1, 2], $this->sizes([
            $this->specimen(),
            $this->specimen(['catalog_number' => 'A-1']),
            $this->specimen(['catalog_number' => 'A-2']),
        ]));
    }

    public function test_the_result_does_not_depend_on_the_input_order(): void
    {
        $a = $this->specimen();
        $b = $this->specimen(['catalog_number' => 'X', 'institution_code' => 'ZMH']);
        $merger = app(SpecimenMerger::class);

        $this->assertSame($merger->group([$a, $b])[0][0]->id, $merger->group([$b, $a])[0][0]->id);
    }

    // ── Map and served items ─────────────────────────────────────────────────

    private function expeditionWith(Specimen ...$specimens): Expedition
    {
        DB::table('expeditions')->insert(['id' => 1, 'wikidata_qid' => 'Q138465315', 'label' => 'Hamburg 1905']);
        foreach ($specimens as $s) DB::table('expedition_occurrences')->insert(['expedition_id' => 1, 'specimen_id' => $s->id]);

        return Expedition::find(1);
    }

    private function servedItems(Expedition $expedition)
    {
        $items = $expedition->mapItems()
            ->leftJoin('specimens', fn($j) => $j->on('map_items.source_id', '=', 'specimens.id')->where('map_items.type', '=', 'specimen'))
            ->select('map_items.id', 'map_items.type', 'map_items.source_id', 'map_items.lat', 'map_items.lon', 'specimens.gbif_id',
                'specimens.catalog_number', 'specimens.locality', 'specimens.recorded_by', 'specimens.image as specimen_image', 'specimens.coord_uncertainty_m')
            ->get();
        app(SpecimenMerger::class)->decorate($items, $expedition);

        return $items;
    }

    public function test_the_map_gets_one_item_that_combines_both_records_and_links_both(): void
    {
        // collection record: catalogue data and image, no coordinates; sampling record: coordinates and locality
        $collection = $this->specimen(['catalog_number' => 'ZMH-K-1', 'institution_code' => 'ZMH', 'image' => 'img.jpg', 'recorded_by' => 'Michaelsen']);
        $sampling   = $this->specimen(['lat' => -32.0, 'lon' => 115.7, 'locality' => 'Fremantle', 'coord_uncertainty_m' => 500, 'event_date' => '1905-05-18']);
        $other      = $this->specimen(['occurrence_id' => 'https://id.zmh-coll.de/other', 'catalog_number' => 'ZMH-K-2']);
        $expedition = $this->expeditionWith($collection, $sampling, $other);

        $count = app(MapBuilderService::class)->build($expedition);

        $this->assertSame(2, $count, 'two objects, three records');
        $merged = $this->servedItems($expedition)->firstWhere('gbif_id', $collection->gbif_id);

        $this->assertSame([$sampling->gbif_id], $merged->other_gbif_ids);
        $this->assertSame('ZMH-K-1', $merged->catalog_number, 'main record wins');
        $this->assertSame('Fremantle', $merged->locality, 'gap filled from the other record');
        $this->assertEquals(-32.0, $merged->lat, 'coordinates from the record that has them');
        $this->assertEquals(500, $merged->coord_uncertainty_m, 'uncertainty describes those coordinates');
        $this->assertSame('1905-05-18', MapItem::where('source_id', $collection->id)->value('date_label'));
        $this->assertArrayNotHasKey('source_id', $merged->getAttributes(), 'internal id is not served');
    }

    public function test_georeference_it_coordinates_win_inside_a_merged_specimen(): void
    {
        $collection = $this->specimen(['catalog_number' => 'ZMH-K-1', 'lat' => 1.0, 'lon' => 1.0, 'coord_source' => 'gbif']);
        $sampling   = $this->specimen(['lat' => -32.0, 'lon' => 115.7, 'coord_source' => 'georeference']);
        $expedition = $this->expeditionWith($collection, $sampling);

        app(MapBuilderService::class)->build($expedition);

        $this->assertEquals(-32.0, MapItem::first()->lat);
        $this->assertSame(1, MapItem::count());
    }

    public function test_nothing_is_deleted_from_the_database(): void
    {
        $expedition = $this->expeditionWith($this->specimen(), $this->specimen());

        app(MapBuilderService::class)->build($expedition);

        $this->assertSame(2, Specimen::count());
        $this->assertSame(2, DB::table('expedition_occurrences')->count());
    }

    public function test_specimens_without_repeats_get_an_empty_list(): void
    {
        $expedition = $this->expeditionWith($this->specimen(['occurrence_id' => 'https://a/1']), $this->specimen(['occurrence_id' => null]));
        app(MapBuilderService::class)->build($expedition);

        foreach ($this->servedItems($expedition) as $item) {
            $this->assertSame([], $item->other_gbif_ids);
        }
    }
}
