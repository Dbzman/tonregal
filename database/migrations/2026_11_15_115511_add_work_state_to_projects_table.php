<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // Wer sitzt gerade dran. Ausdrücklich gesetzt, nicht aus
            // Dateiereignissen abgeleitet.
            $table->foreignId('working_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('working_since')->nullable();

            // Ältester Zeitstempel im Projekt — wann das angefangen wurde.
            $table->timestamp('started_at')->nullable();

            // Kleineres Bild fürs Raster, das große bleibt fürs Detail.
            $table->string('shot_small')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('working_user_id');
            $table->dropColumn(['working_since', 'started_at', 'shot_small']);
        });
    }
};
