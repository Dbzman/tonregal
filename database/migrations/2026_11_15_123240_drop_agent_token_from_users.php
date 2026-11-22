<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite braucht den Index weg, bevor die Spalte fallen darf.
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_agent_token_unique');
            $table->dropIndex('users_syncthing_device_index');
        });

        Schema::table('users', function (Blueprint $table) {
            // Wandert ans Gerät: ein Benutzer kann mehrere Rechner haben.
            $table->dropColumn(['agent_token', 'agent_seen_at', 'syncthing_device']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('agent_token')->nullable()->unique();
            $table->timestamp('agent_seen_at')->nullable();
            $table->string('syncthing_device')->nullable()->index();
        });
    }
};
