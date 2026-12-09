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

    public static function forgetParticipationDatesSupport(): void
    {
        self::$participationDates = null;
    }

    public function people()
    {
        $relation = $this->belongsToMany(Person::class, 'expedition_people');

        return self::participationDatesSupported() ? $relation->withPivot('start_time', 'end_time') : $relation;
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