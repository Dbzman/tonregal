<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * „Eingang" hieß dasselbe wie „noch nicht entschieden".
     */
    public function up(): void
    {
        DB::table('projects')->where('status', 'eingang')->update(['status' => null]);
    }
};
