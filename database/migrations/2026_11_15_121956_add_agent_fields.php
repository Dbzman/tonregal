<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // 'manual' = jemand hat geklickt, 'agent' = Logic hat es offen.
            // Eine von Hand gesetzte Sperre nimmt der Agent nie weg.
            $table->string('working_source')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('agent_token')->nullable()->unique();
            $table->timestamp('agent_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('working_source'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['agent_token', 'agent_seen_at']));
    }
};
