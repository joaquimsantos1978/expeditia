<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expedition_occurrences', function (Blueprint $table) {
            // When the last full resync confirmed this specimen link. A resync stamps the links
            // it finds and deletes the ones it did not at the end, so the expedition's counts
            // never drop while it runs.
            $table->timestamp('seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('expedition_occurrences', function (Blueprint $table) {
            $table->dropColumn('seen_at');
        });
    }
};