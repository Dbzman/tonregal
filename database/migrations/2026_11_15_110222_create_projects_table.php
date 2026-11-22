<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();

            // Identität
            $table->string('uid')->nullable()->unique();
            $table->string('rel_path')->index();
            $table->string('name');
            $table->string('folder')->index();
            $table->string('fingerprint')->nullable()->index();
            $table->string('shape')->nullable()->index();

            // Aus dem Projekt gelesen
            $table->unsignedInteger('tracks')->nullable();
            $table->unsignedInteger('audio_count')->default(0);
            $table->unsignedInteger('unused_count')->default(0);
            $table->float('bpm')->nullable();
            $table->string('song_key')->nullable();
            $table->string('signature')->nullable();
            $table->string('logic_version')->nullable();
            $table->unsignedSmallInteger('alternatives')->default(0);
            $table->json('alternative_names')->nullable();
            $table->json('audio_names')->nullable();
            $table->unsignedSmallInteger('backups')->default(0);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestamp('saved_at')->nullable();

            // Abgeleitet
            $table->string('category')->nullable()->index();
            $table->string('shot')->nullable();
            $table->string('shot_stamp')->nullable();
            $table->string('bounce')->nullable();
            $table->string('family')->nullable()->index();
            $table->unsignedBigInteger('family_bytes')->nullable();

            // Von Hand gepflegt
            $table->string('status')->nullable()->index();
            $table->text('note')->nullable();

            // Zustand
            $table->boolean('incomplete')->default(false);
            $table->timestamp('missing_since')->nullable();
            $table->timestamp('scanned_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
