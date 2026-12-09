<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expedition_people', function (Blueprint $table) {
            // A participant's own dates on the expedition (Wikidata qualifiers on
            // P710 / P1344): people join late and leave early. Same format as
            // expeditions.start_time: "1905", "1905-05" or "1905-05-18".
            $table->string('start_time', 32)->nullable();
            $table->string('end_time', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('expedition_people', function (Blueprint $table) {
            $table->dropColumn(['start_time', 'end_time']);
        });
    }
};
