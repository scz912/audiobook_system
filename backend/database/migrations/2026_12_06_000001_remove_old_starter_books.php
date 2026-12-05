<?php

use App\Services\StarterLibrary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/* Removes the first six starter books from every account, now that the
   default books (App\Services\DefaultBooks) replace them:
   linear "3 Kids playing ball together", "Rahsia di Sebalik Kulit Manggis"
   and "A tree with emotion"; interactive "Favourite fruit", "Favourite
   fruit 2" and "My favourite food". The demo account's originals go too,
   with every family's copy, their pages and any hub post sharing one.
   Can't be undone. */
return new class extends Migration
{
    public function up(): void
    {
        $removed = StarterLibrary::removeRetired();
        Log::info('old starter books removed', ['books' => $removed]);
    }

    // The books and their pages are gone; nothing to put back.
    public function down(): void
    {
    }
};
