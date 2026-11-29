<?php

namespace App\Services;

use App\Models\Expedition;
use App\Models\Specimen;
use Illuminate\Support\Facades\DB;

/**
 * The same occurrence is sometimes published in two GBIF datasets (e.g. a
 * sampling-event dataset and the museum's collection dataset) under the same
 * occurrenceID. GBIF gives each its own key, so Expeditia stores two rows — and
 * should show them as ONE specimen with a link to each.
 *
 * Nothing is merged in the database: every row stays (syncs work by GBIF key);
 * only the expedition's map items and what is served from them are merged.
 *
 * Being wrong the other way — folding two physical objects into one — is worse
 * than showing a duplicate, so the rule is strict. Records merge only when they:
 *   - share an occurrenceID that is globally unique by construction (a URI, URN
 *     or UUID; a bare "1" or "12345" may well repeat between collections),
 *   - come from different datasets, and
 *   - do not contradict each other on institution code or catalogue number.
 * Herbarium or museum duplicates (two objects) have their own occurrenceIDs and
 * stay separate.
 */
class SpecimenMerger
{
    /** Fields taken from another record of the group when the main one has none. */
    private const FILLABLE_GAPS = [
        'scientific_name', 'family', 'kingdom', 'type_status', 'recorded_by', 'identified_by',
        'institution_code', 'collection_code', 'catalog_number', 'event_date', 'year',
        'locality', 'verbatim_locality', 'higher_geography', 'state_province', 'county',
        'municipality', 'country', 'country_code',
    ];

    public function isGlobalIdentifier(?string $id): bool
    {
        return (bool) preg_match(
            '~^(?:https?://\S+|urn:[a-z0-9][a-z0-9-]{0,31}:\S+|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$~i',
            trim((string) $id)
        );
    }

    /**
     * Group specimens into the objects they describe.
     *
     * @param  iterable<Specimen> $specimens
     * @return array<int, array<int, Specimen>> each group is a list, the main (most complete) record first
     */
    public function group(iterable $specimens): array
    {
        $groups  = [];
        $buckets = [];

        foreach ($specimens as $specimen) {
            if ($this->isGlobalIdentifier($specimen->occurrence_id)) {
                $buckets[trim($specimen->occurrence_id)][] = $specimen;
            } else {
                $groups[] = [$specimen];
            }
        }

        foreach ($buckets as $members) {
            // Most complete first (ties by id), so the result does not depend on input order
            usort($members, fn($a, $b) => [$this->richness($b), $a->id] <=> [$this->richness($a), $b->id]);

            $clusters = [];
            foreach ($members as $member) {
                foreach ($clusters as &$cluster) {
                    if ($this->compatibleWithAll($member, $cluster)) {
                        $cluster[] = $member;
                        continue 2;
                    }
                }
                unset($cluster);
                $clusters[] = [$member];
            }
            unset($cluster);

            array_push($groups, ...$clusters);
        }

        return $groups;
    }

    /**
     * Which record of a group supplies the coordinates: a georeference.it one wins
     * (as everywhere in Expeditia), then the main record, then any that has some.
     *
     * @param array<int, Specimen> $group
     */
    public function coordinateSource(array $group): ?Specimen
    {
        $located = array_values(array_filter($group, fn($s) => $s->lat !== null && $s->lon !== null));

        foreach ($located as $s) {
            if ($s->coord_source === 'georeference') return $s;
        }

        return $located[0] ?? null;   // groups are main-record first
    }

    /** First non-empty value of $field in the group, main record first. */
    public function firstValue(array $group, string $field): mixed
    {
        foreach ($group as $s) {
            if (filled($s->{$field})) return $s->{$field};
        }

        return null;
    }

    /**
     * Add what the merge knows to items read from map_items joined to specimens:
     * `other_gbif_ids` (the other records of the same object) and, on those items,
     * the values the main record lacks. Items must carry `type` and `source_id`.
     * `source_id` is removed again, as it is an internal id.
     */
    public function decorate(iterable $items, Expedition $expedition): void
    {
        $byMember = $this->mergedGroupsOf($expedition);

        foreach ($items as $item) {
            $sourceId = $item->source_id;
            $isSpecimen = $item->type === 'specimen';
            unset($item->source_id);

            if (!$isSpecimen) continue;

            $group = $byMember[$sourceId] ?? null;
            $item->other_gbif_ids = [];
            if (!$group) continue;

            $item->other_gbif_ids = array_values(array_map(
                fn($s) => (string) $s->gbif_id,
                array_filter($group, fn($s) => $s->id != $sourceId)
            ));

            $has = $item->getAttributes();
            foreach (self::FILLABLE_GAPS as $field) {
                if (array_key_exists($field, $has) && blank($has[$field])) {
                    $item->{$field} = $this->firstValue($group, $field);
                }
            }
            if (array_key_exists('specimen_image', $has) && blank($has['specimen_image'])) {
                $item->specimen_image = $this->firstValue($group, 'image');
            }

            // Uncertainty and provenance describe the coordinates actually shown
            $located = $this->coordinateSource($group);
            foreach (['coord_uncertainty_m', 'coord_source', 'coord_status'] as $field) {
                if ($located && array_key_exists($field, $has)) $item->{$field} = $located->{$field};
            }
        }
    }

    /**
     * The expedition's merged groups, keyed by the id of EVERY specimen in them.
     * Cheap for the usual case: nothing is loaded unless an occurrenceID repeats.
     *
     * @return array<int, array<int, Specimen>>
     */
    public function mergedGroupsOf(Expedition $expedition): array
    {
        $repeated = DB::table('specimens')
            ->join('expedition_occurrences', 'expedition_occurrences.specimen_id', '=', 'specimens.id')
            ->where('expedition_occurrences.expedition_id', $expedition->id)
            ->whereNotNull('specimens.occurrence_id')
            ->groupBy('specimens.occurrence_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('specimens.occurrence_id');

        if ($repeated->isEmpty()) return [];

        $byMember = [];
        foreach ($repeated->chunk(500) as $chunk) {
            $members = $expedition->specimens()->whereIn('specimens.occurrence_id', $chunk->all())->get();

            foreach ($this->group($members) as $group) {
                if (count($group) < 2) continue;
                foreach ($group as $s) $byMember[$s->id] = $group;
            }
        }

        return $byMember;
    }

    private function compatibleWithAll(Specimen $candidate, array $cluster): bool
    {
        foreach ($cluster as $other) {
            if (filled($candidate->dataset_key) && $candidate->dataset_key === $other->dataset_key) return false;
            if ($this->contradicts($candidate->institution_code, $other->institution_code)) return false;
            if ($this->contradicts($candidate->catalog_number, $other->catalog_number)) return false;
        }

        return true;
    }

    private function contradicts(?string $a, ?string $b): bool
    {
        return filled($a) && filled($b) && mb_strtolower(trim($a)) !== mb_strtolower(trim($b));
    }

    private function richness(Specimen $s): int
    {
        return (filled($s->catalog_number) ? 8 : 0)
            + (filled($s->institution_code) ? 4 : 0)
            + (filled($s->image) ? 2 : 0)
            + (filled($s->recorded_by) ? 1 : 0);
    }
}
