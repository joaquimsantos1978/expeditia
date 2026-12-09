<?php

namespace Tests\Unit\Services;

use App\Services\WikidataService;
use Tests\TestCase;

class WikidataParticipationDatesTest extends TestCase
{
    private function time(string $iso, int $precision = 11): array
    {
        return ['datavalue' => ['value' => ['time' => $iso, 'precision' => $precision]]];
    }

    private function statement(string $qid, array $qualifiers = []): array
    {
        return ['mainsnak' => ['datavalue' => ['value' => ['id' => $qid]]], 'qualifiers' => $qualifiers];
    }

    private function expedition(array ...$participants): array
    {
        return ['claims' => ['P710' => $participants]];
    }

    // ── on the expedition's participant statements ───────────────────────────

    public function test_start_and_end_qualifiers_are_read(): void
    {
        $e = $this->expedition($this->statement('Q1', [
            'P580' => [$this->time('+1905-05-18T00:00:00Z')],
            'P582' => [$this->time('+1905-07-02T00:00:00Z')],
        ]));

        $this->assertSame(['Q1' => ['start' => '1905-05-18', 'end' => '1905-07-02']], (new WikidataService())->extractParticipantDates($e));
    }

    public function test_only_participants_with_dates_are_listed(): void
    {
        $e = $this->expedition(
            $this->statement('Q1', ['P3831' => [['datavalue' => ['value' => ['id' => 'Q18805']]]]]), // a role, no dates
            $this->statement('Q2'),
            $this->statement('Q3', ['P580' => [$this->time('+1905-05-18T00:00:00Z')]]),
        );

        $this->assertSame(['Q3' => ['start' => '1905-05-18']], (new WikidataService())->extractParticipantDates($e));
    }

    public function test_a_point_in_time_means_start_and_end_are_the_same(): void
    {
        $e = $this->expedition($this->statement('Q1', ['P585' => [$this->time('+1846-02-26T00:00:00Z')]]));

        $this->assertSame(['Q1' => ['start' => '1846-02-26', 'end' => '1846-02-26']], (new WikidataService())->extractParticipantDates($e));
    }

    public function test_a_point_in_time_is_ignored_when_there_is_a_start_or_end(): void
    {
        $e = $this->expedition($this->statement('Q1', [
            'P580' => [$this->time('+1845-06-24T00:00:00Z')],
            'P585' => [$this->time('+1846-02-26T00:00:00Z')],
        ]));

        $this->assertSame(['Q1' => ['start' => '1845-06-24']], (new WikidataService())->extractParticipantDates($e));
    }

    public function test_dates_are_taken_at_the_precision_wikidata_recorded(): void
    {
        // "1822" is stored as 1822-01-01 with precision "year"
        $e = $this->expedition($this->statement('Q1', [
            'P580' => [$this->time('+1819-01-01T00:00:00Z', 9)],
            'P582' => [$this->time('+1822-01-01T00:00:00Z', 9)],
        ]), $this->statement('Q2', [
            'P580' => [$this->time('+1899-08-01T00:00:00Z', 10)],
            'P582' => [$this->time('+1900-04-01T00:00:00Z', 10)],
        ]));

        $dates = (new WikidataService())->extractParticipantDates($e);

        $this->assertSame(['start' => '1819', 'end' => '1822'], $dates['Q1']);
        $this->assertSame(['start' => '1899-08', 'end' => '1900-04'], $dates['Q2']);
    }

    public function test_several_statements_for_one_person_give_the_widest_span(): void
    {
        $e = $this->expedition(
            $this->statement('Q1', ['P580' => [$this->time('+1905-06-01T00:00:00Z')], 'P582' => [$this->time('+1905-07-01T00:00:00Z')]]),
            $this->statement('Q1', ['P580' => [$this->time('+1905-02-10T00:00:00Z')], 'P582' => [$this->time('+1905-03-01T00:00:00Z')]]),
        );

        $this->assertSame(['Q1' => ['start' => '1905-02-10', 'end' => '1905-07-01']], (new WikidataService())->extractParticipantDates($e));
    }

    public function test_unknown_value_qualifiers_do_not_break_anything(): void
    {
        // Wikidata's "unknown value" has no datavalue
        $e = $this->expedition($this->statement('Q1', ['P580' => [['snaktype' => 'somevalue']], 'P582' => [['snaktype' => 'novalue']]]));

        $this->assertSame([], (new WikidataService())->extractParticipantDates($e));
    }

    // ── on the person's own "participant in" statements ──────────────────────

    public function test_the_persons_own_statement_about_this_expedition_is_read(): void
    {
        $person = ['claims' => ['P1344' => [
            $this->statement('Q2328', ['P580' => [$this->time('+1819-01-01T00:00:00Z', 9)], 'P582' => [$this->time('+1822-01-01T00:00:00Z', 9)]]),
            $this->statement('Q2305', ['P580' => [$this->time('+1845-01-01T00:00:00Z', 9)]]),   // another expedition
        ]]];

        $this->assertSame(['start' => '1819', 'end' => '1822'], (new WikidataService())->extractParticipationFromPerson($person, 'Q2328'));
        $this->assertSame([], (new WikidataService())->extractParticipationFromPerson($person, 'Q9999'));
    }

    public function test_the_expeditions_statement_wins_and_the_persons_fills_the_gaps(): void
    {
        $wd = new WikidataService();

        $this->assertSame(
            ['start' => '1905-05', 'end' => '1905-08'],
            $wd->mergeParticipationDates(['start' => '1905-05'], ['start' => '1905-01', 'end' => '1905-08'])
        );
        $this->assertSame(['start' => '1905'], $wd->mergeParticipationDates([], ['start' => '1905']));
        $this->assertSame([], $wd->mergeParticipationDates([], []));
    }
}
