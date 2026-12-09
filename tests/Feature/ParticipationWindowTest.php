<?php

namespace Tests\Feature;

use App\Http\Controllers\SyncController;
use App\Models\Expedition;
use App\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A person's specimens are matched to an expedition by date. People often join
 * late and leave early, so when Wikidata gives a participant's own dates, those
 * (not the expedition's) are the window.
 */
class ParticipationWindowTest extends TestCase
{
    private int $n = 0;

    protected function tearDown(): void
    {
        Expedition::forgetParticipationDatesSupport();
        parent::tearDown();
    }

    private function schema(bool $participationColumns = true): void
    {
        Expedition::forgetParticipationDatesSupport();

        Schema::create('expeditions', function ($t) {
            $t->increments('id');
            foreach (['wikidata_qid', 'label', 'start_time', 'end_time'] as $c) $t->string($c)->nullable();
            $t->timestamps();
        });
        Schema::create('people', function ($t) {
            $t->increments('id');
            $t->string('wikidata_qid')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('specimens', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('person_id')->nullable();
            $t->string('gbif_id')->nullable();
            $t->string('event_date')->nullable();
            $t->timestamps();
        });
        Schema::create('expedition_occurrences', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('specimen_id');
            $t->unsignedInteger('person_id')->nullable();
        });
        Schema::create('expedition_people', function ($t) use ($participationColumns) {
            $t->unsignedInteger('expedition_id');
            $t->unsignedInteger('person_id');
            if ($participationColumns) {
                $t->string('start_time', 32)->nullable();
                $t->string('end_time', 32)->nullable();
            }
        });
    }

    private function expedition(?string $start, ?string $end): Expedition
    {
        $id = DB::table('expeditions')->insertGetId(['wikidata_qid' => 'Q1', 'label' => 'Test', 'start_time' => $start, 'end_time' => $end]);

        return Expedition::find($id);
    }

    /** A person with specimens on the given dates; returns [person, [date => specimen id]]. */
    private function person(Expedition $e, ?string $ownStart, ?string $ownEnd, array $dates): array
    {
        $personId = DB::table('people')->insertGetId(['wikidata_qid' => 'Q' . (100 + ++$this->n), 'name' => 'P' . $this->n]);
        $row = ['expedition_id' => $e->id, 'person_id' => $personId];
        if (Schema::hasColumn('expedition_people', 'start_time')) $row += ['start_time' => $ownStart, 'end_time' => $ownEnd];
        DB::table('expedition_people')->insert($row);

        $ids = [];
        foreach ($dates as $date) {
            $ids[$date] = DB::table('specimens')->insertGetId(['person_id' => $personId, 'gbif_id' => (string) (1000 + $this->n * 100 + count($ids)), 'event_date' => $date]);
        }

        return [Person::find($personId), $ids];
    }

    /** @return string[] the event dates that ended up linked to the expedition */
    private function linkedDates(Expedition $e, Person $p, array $ids): array
    {
        $m = new ReflectionMethod(SyncController::class, 'linkSpecimensToExpedition');
        $m->setAccessible(true);
        $m->invoke(app(SyncController::class), $p, $e);

        $linked = DB::table('expedition_occurrences')->where('expedition_id', $e->id)->pluck('specimen_id')->all();
        $out = array_keys(array_filter($ids, fn($id) => in_array($id, $linked)));
        sort($out);

        return $out;
    }

    private const DATES = ['1905-03-10', '1905-05-18', '1905-06-30', '1905-08-01'];

    public function test_a_participant_with_own_dates_only_gets_the_specimens_from_those_dates(): void
    {
        $this->schema();
        $e = $this->expedition('1905-01-01', '1905-12-31');
        [$p, $ids] = $this->person($e, '1905-05-01', '1905-06-30', self::DATES);

        $this->assertSame(['1905-05-18', '1905-06-30'], $this->linkedDates($e, $p, $ids));
    }

    public function test_a_participant_without_own_dates_uses_the_expeditions(): void
    {
        $this->schema();
        $e = $this->expedition('1905-01-01', '1905-12-31');
        [$p, $ids] = $this->person($e, null, null, self::DATES);

        $this->assertSame(self::DATES, $this->linkedDates($e, $p, $ids));
    }

    public function test_a_participant_who_joined_late_keeps_the_expeditions_end(): void
    {
        $this->schema();
        $e = $this->expedition('1905-01-01', '1905-12-31');
        [$p, $ids] = $this->person($e, '1905-07-01', null, self::DATES);

        $this->assertSame(['1905-08-01'], $this->linkedDates($e, $p, $ids));
    }

    public function test_a_participant_who_left_early_keeps_the_expeditions_start(): void
    {
        $this->schema();
        $e = $this->expedition('1905-01-01', '1905-12-31');
        [$p, $ids] = $this->person($e, null, '1905-05-31', self::DATES);

        $this->assertSame(['1905-03-10', '1905-05-18'], $this->linkedDates($e, $p, $ids));
    }

    public function test_year_precision_dates_cover_the_whole_year(): void
    {
        $this->schema();
        $e = $this->expedition('1900', '1910');
        [$p, $ids] = $this->person($e, '1905', '1905', ['1904-12-31', '1905-02-01', '1905-11-02', '1906-01-02']);

        $this->assertSame(['1905-02-01', '1905-11-02'], $this->linkedDates($e, $p, $ids));
    }

    public function test_own_dates_are_enough_when_the_expedition_has_none(): void
    {
        $this->schema();
        $e = $this->expedition(null, null);
        [$p, $ids] = $this->person($e, '1905-05-01', '1905-06-30', self::DATES);

        $this->assertSame(['1905-05-18', '1905-06-30'], $this->linkedDates($e, $p, $ids));
    }

    public function test_no_dates_anywhere_still_links_nothing(): void
    {
        $this->schema();
        $e = $this->expedition(null, null);
        [$p, $ids] = $this->person($e, null, null, self::DATES);

        $this->assertSame([], $this->linkedDates($e, $p, $ids));
    }

    public function test_another_participants_dates_do_not_leak(): void
    {
        $this->schema();
        $e = $this->expedition('1905-01-01', '1905-12-31');
        [$narrow, $narrowIds] = $this->person($e, '1905-05-01', '1905-06-30', self::DATES);
        [$full, $fullIds]     = $this->person($e, null, null, self::DATES);

        $this->assertSame(['1905-05-18', '1905-06-30'], $this->linkedDates($e, $narrow, $narrowIds));
        $this->assertSame(self::DATES, $this->linkedDates($e, $full, $fullIds));
    }

    public function test_the_code_works_before_the_columns_exist(): void
    {
        // deployed before the ALTER TABLE was run: the expedition's dates apply, nothing breaks
        $this->schema(participationColumns: false);
        $e = $this->expedition('1905-01-01', '1905-12-31');
        [$p, $ids] = $this->person($e, null, null, self::DATES);

        $this->assertFalse(Expedition::participationDatesSupported());
        $this->assertSame(self::DATES, $this->linkedDates($e, $p, $ids));
        $this->assertCount(1, $e->people()->get(), 'the people relation works without the columns too');
    }

    public function test_the_pivot_dates_are_available_on_the_expeditions_people(): void
    {
        $this->schema();
        $e = $this->expedition('1905-01-01', '1905-12-31');
        $this->person($e, '1905-05-01', '1905-06-30', []);

        $pivot = $e->people()->get()->first()->pivot;

        $this->assertSame('1905-05-01', $pivot->start_time);
        $this->assertSame('1905-06-30', $pivot->end_time);
    }
}
