<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Ein Rechner, an dem mehrere sitzen: keine dauerhafte Anmeldung,
            // die Auswahl kommt jedes Mal.
            $table->boolean('shared')->default(false);

            // Kurze Syncthing-Geräte-ID, um Dateiänderungen zuzuordnen.
            $table->string('syncthing_device')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['shared', 'syncthing_device']);
        });
    }
};
