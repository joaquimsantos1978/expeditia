<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expedition_people', function (Blueprint $table) {
            // What Wikidata says about a participant on this expedition besides their
            // dates, as JSON: {"roles":[{"qid":"Q33231","label":"photographer"}],
            // "end_cause":{"qid":"Q4","label":"death"}}
            $table->text('details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('expedition_people', function (Blueprint $table) {
            $table->dropColumn('details');
        });
    }
};
