<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class ExpeditionOccurrence extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'expedition_id', 'specimen_id', 'person_id', 'seen_at',
    ];

    protected $casts = ['seen_at' => 'datetime'];

    private static ?bool $seenSupported = null;

    /**
     * Whether the `seen_at` column exists. A full resync uses it to mark the links it
     * confirms and sweep the rest at the end, instead of emptying them at the start.
     * Checked at run time because migrations cannot be run on the shared host: until the
     * column is added by hand, a resync clears the links first, as it always did.
     */
    public static function seenSupported(): bool
    {
        return self::$seenSupported ??= Schema::hasColumn('expedition_occurrences', 'seen_at');
    }

    public static function forgetSeenSupport(): void
    {
        self::$seenSupported = null;
    }

    public function expedition()
    {
        return $this->belongsTo(Expedition::class);
    }

    public function specimen()
    {
        return $this->belongsTo(Specimen::class);
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }
}