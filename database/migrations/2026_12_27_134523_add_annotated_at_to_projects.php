<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stand von Status, Notiz und Verlauf, wie er auch in der Projektdatei
     * steht. Als Text, weil Millisekunden zählen und ISO sich so vergleichen
     * lässt.
     */
    public function up(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->string('annotated_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('annotated_at'));
    }
};
