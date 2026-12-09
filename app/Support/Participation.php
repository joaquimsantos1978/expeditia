<?php

namespace App\Support;

/**
 * What the expedition_people row says about one person on one expedition, in the
 * form every page and the API show it: own dates, roles (photographer,
 * ornithologist...), and the cause that ended their participation (death...).
 */
class Participation
{
    /**
     * @param  object|null $pivot the pivot of Expedition::people() or Person::expeditions()
     * @return array{start: ?string, end: ?string, when: ?string, roles: string[], end_cause: ?string}
     */
    public static function fromPivot($pivot): array
    {
        $start = ($pivot->start_time ?? null) ?: null;
        $end   = ($pivot->end_time ?? null) ?: null;

        $details = json_decode((string) ($pivot->details ?? ''), true);
        $details = is_array($details) ? $details : [];

        $when = $start && $end ? ($start === $end ? $start : $start . ' – ' . $end)
              : ($start ? 'from ' . $start : ($end ? 'until ' . $end : null));

        return [
            'start'     => $start,
            'end'       => $end,
            'when'      => $when,
            'roles'     => array_values(array_filter(array_map(fn($r) => $r['label'] ?? null, $details['roles'] ?? []))),
            'end_cause' => ($details['end_cause']['label'] ?? null) ?: null,
        ];
    }

    /** One line, e.g. "photographer, ornithologist · 1905-05 – 1905-07 · end cause: death"; '' when there is nothing. */
    public static function summary(array $p): string
    {
        return implode(' · ', array_filter([
            $p['roles'] ? implode(', ', $p['roles']) : null,
            $p['when'],
            $p['end_cause'] ? 'end cause: ' . $p['end_cause'] : null,
        ]));
    }
}
