<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('platform')->nullable();

            // Nur der Hash wird gespeichert; den Token sieht man genau einmal.
            $table->string('token_hash')->unique();

            // Kurze Syncthing-Geräte-ID, falls dieser Rechner auch synct.
            $table->string('syncthing_device')->nullable()->index();

            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
