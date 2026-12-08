<?php

use App\Services\DefaultBooks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* The default books were made with "Paige" as their author, which the
   player showed on every page. Clear it on the originals and every
   family's copy (only those books, and only that author). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('audiobooks')
            ->where('author', 'Paige')
            ->whereIn(DB::raw('LOWER(title)'), array_map('mb_strtolower', DefaultBooks::titles()))
            // A new updated_at, so phones that saved these books fetch them again.
            ->update(['author' => null, 'updated_at' => now()]);
    }

    public function down(): void
    {
    }
};
