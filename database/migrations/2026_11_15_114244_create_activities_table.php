<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();

            // Null, wenn niemand angemeldet war (Scanner) oder die Änderung
            // von außen kam und nur ein Gerät bekannt ist.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // comment, status, note, file
            $table->string('kind')->index();

            // app oder syncthing — damit sichtbar bleibt, wie sicher die
            // Zuordnung ist.
            $table->string('source')->default('app');

            $table->text('body')->nullable();

            /** @var array{from?: string|null, to?: string|null, device?: string, files?: int} */
            $table->json('meta')->nullable();

            $table->timestamps();

            $table->index(['project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activities');
    }
};
