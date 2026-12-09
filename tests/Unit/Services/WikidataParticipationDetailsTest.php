<?php

namespace Tests\Unit\Services;

use App\Services\WikidataService;
use App\Support\Participation;
use Tests\TestCase;

class WikidataParticipationDetailsTest extends TestCase
{
    private function items(string $property, string ...$qids): array
    {
        return [$property => array_map(fn($q) => ['datavalue' => ['value' => ['id' => $q]]], $qids)];
    }

    private function statement(string $qid, array $qualifiers = []): array
    {
        return ['mainsnak' => ['datavalue' => ['value' => ['id' => $qid]]], 'qualifiers' => $qualifiers];
    }

    private function expedition(array ...$participants): array
    {
        return ['claims' => ['P710' => $participants]];
    }

    public function test_several_roles_of_one_participant_are_read(): void
    {
        $e = $this->expedition($this->statement('Q1', $this->items('P3831', 'Q33231', 'Q1028181')));

        $this->assertSame(['Q1' => ['roles' => ['Q33231', 'Q1028181']]], (new WikidataService())->extractParticipantDetails($e));
    }

    public function test_role_position_and_end_cause_qualifiers_are_all_picked_up(): void
    {
        $e = $this->expedition($this->statement('Q1',
            $this->items('P3831', 'Q33231')
            + $this->items('P39', 'Q1')            // position held
            + $this->items('P1534', 'Q4')));       // end cause: death

        $this->assertSame(['Q1' => ['roles' => ['Q33231', 'Q1'], 'end_cause' => 'Q4']], (new WikidataService())->extractParticipantDetails($e));
    }

    public function test_participants_with_nothing_to_show_are_left_out(): void
    {
        $e = $this->expedition(
            $this->statement('Q1'),
            $this->statement('Q2', ['P580' => [['datavalue' => ['value' => ['time' => '+1905-00-00T00:00:00Z', 'precision' => 9]]]]]),  // only a date
            $this->statement('Q3', $this->items('P3831', 'Q33231')),
        );

        $this->assertSame(['Q3' => ['roles' => ['Q33231']]], (new WikidataService())->extractParticipantDetails($e));
    }

    public function test_repeated_statements_and_repeated_roles_are_combined_without_duplicates(): void
    {
        $e = $this->expedition(
            $this->statement('Q1', $this->items('P3831', 'Q33231', 'Q33231')),
            $this->statement('Q1', $this->items('P3831', 'Q33231', 'Q777')),
        );

        $this->assertSame(['Q1' => ['roles' => ['Q33231', 'Q777']]], (new WikidataService())->extractParticipantDetails($e));
    }

    public function test_unknown_value_roles_are_ignored(): void
    {
        $e = $this->expedition($this->statement('Q1', ['P3831' => [['snaktype' => 'somevalue']]]));

        $this->assertSame([], (new WikidataService())->extractParticipantDetails($e));
    }

    public function test_the_persons_own_statement_about_this_expedition_gives_roles_too(): void
    {
        $person = ['claims' => ['P1344' => [
            $this->statement('Q2328', $this->items('P2868', 'Q33231') + $this->items('P1534', 'Q4')),
            $this->statement('Q2305', $this->items('P2868', 'Q999')),    // another expedition
        ]]];
        $wd = new WikidataService();

        $this->assertSame(['roles' => ['Q33231'], 'end_cause' => 'Q4'], $wd->extractParticipationDetailsFromPerson($person, 'Q2328'));
        $this->assertSame([], $wd->extractParticipationDetailsFromPerson($person, 'Q9999'));
    }

    public function test_roles_from_both_sides_are_added_and_the_expeditions_end_cause_wins(): void
    {
        $merged = (new WikidataService())->mergeParticipationDetails(
            ['roles' => ['Q1', 'Q2'], 'end_cause' => 'Q4'],
            ['roles' => ['Q2', 'Q3'], 'end_cause' => 'Q5'],
        );

        $this->assertSame(['roles' => ['Q1', 'Q2', 'Q3'], 'end_cause' => 'Q4'], $merged);
        $this->assertSame([], (new WikidataService())->mergeParticipationDetails([], []));
    }

    // ── How it is presented ──────────────────────────────────────────────────

    private function pivot(array $attrs): object
    {
        return (object) $attrs;
    }

    public function test_the_stored_row_becomes_what_the_pages_show(): void
    {
        $p = Participation::fromPivot($this->pivot([
            'start_time' => '1905-05', 'end_time' => '1905-07',
            'details'    => json_encode(['roles' => [['qid' => 'Q1', 'label' => 'photographer'], ['qid' => 'Q2', 'label' => 'ornithologist']], 'end_cause' => ['qid' => 'Q4', 'label' => 'death']]),
        ]));

        $this->assertSame(['photographer', 'ornithologist'], $p['roles']);
        $this->assertSame('1905-05 – 1905-07', $p['when']);
        $this->assertSame('death', $p['end_cause']);
        $this->assertSame('photographer, ornithologist · 1905-05 – 1905-07 · end cause: death', Participation::summary($p));
    }

    public function test_dates_are_worded_by_which_ends_are_known(): void
    {
        $when = fn($s, $e) => Participation::fromPivot($this->pivot(['start_time' => $s, 'end_time' => $e]))['when'];

        $this->assertSame('1905-05-18', $when('1905-05-18', '1905-05-18'));
        $this->assertSame('from 1905', $when('1905', null));
        $this->assertSame('until 1906', $when(null, '1906'));
        $this->assertNull($when(null, null));
    }

    public function test_a_row_with_nothing_or_no_pivot_at_all_gives_an_empty_summary(): void
    {
        $this->assertSame('', Participation::summary(Participation::fromPivot(null)));
        $this->assertSame('', Participation::summary(Participation::fromPivot($this->pivot(['details' => 'not json']))));
        $this->assertSame([], Participation::fromPivot(null)['roles']);
    }
}
