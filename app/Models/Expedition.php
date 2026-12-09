<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Expedition extends Model
{
    protected $fillable = [
        'wikidata_qid', 'label', 'description', 'image',
        'start_time', 'end_time', 'synced_at',
        'short_name', 'commanded_by', 'vessel', 'organizer',
        'goal', 'field_of_work', 'country', 'named_after',
        'external_url', 'end_cause', 'follows_qid', 'followed_by_qid',
        'num_participants', 'num_deaths',
        'wikipedia_url',
    ];

    private static ?bool $participationDates = null;
    private static ?bool $participationDetails = null;

    /**
     * Whether expedition_people has the columns for a participant's own dates.
     * Checked rather than assumed so the code can be deployed before the
     * ALTER TABLE is run (no shell access on the host to run a migration): the
     * feature simply stays off until the columns exist.
     */
    public static function participationDatesSupported(): bool
    {
        return self::$participationDates ??= Schema::hasColumn('expedition_people', 'start_time');
    }

    /** Same for the `details` column (roles and end cause). */
    public static function participationDetailsSupported(): bool
    {
        return self::$participationDetails ??= Schema::hasColumn('expedition_people', 'details');
    }

    public static function forgetParticipationDatesSupport(): void
    {
        self::$participationDates = null;
        self::$participationDetails = null;
    }

    /** The extra expedition_people columns that exist, for withPivot(). */
    public static function participationPivotColumns(): array
    {
        return array_merge(
            self::participationDatesSupported() ? ['start_time', 'end_time'] : [],
            self::participationDetailsSupported() ? ['details'] : [],
        );
    }
    public function people()
    {
        $relation = $this->belongsToMany(Person::class, 'expedition_people');

        $columns = self::participationPivotColumns();

        return $columns ? $relation->withPivot(...$columns) : $relation;
    }

    public function points()
    {
        return $this->hasMany(Point::class)->orderBy('order');
    }

    public function occurrences()
    {
        return $this->hasMany(ExpeditionOccurrence::class);
    }

    public function specimens()
    {
        return $this->belongsToMany(Specimen::class, 'expedition_occurrences');
    }

    public function mapItems()
    {
        return $this->hasMany(MapItem::class)->orderBy('order');
    }
}