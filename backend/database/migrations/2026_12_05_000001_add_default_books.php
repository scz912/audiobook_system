<?php

use App\Services\DefaultBooks;
use App\Services\StarterLibrary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/* Adds the 15 default books (App\Services\DefaultBooks) and gives every
   existing account its own copy, like the first starter books. New
   accounts get them at sign-up through StarterLibrary. Pictures come
   later: php artisan books:draw-defaults. Runs once, so a family that
   deletes a book doesn't get it back. */
return new class extends Migration
{
    public function up(): void
    {
        $made = DefaultBooks::install();
        $sources = DefaultBooks::originals();
        Log::info('default books: installed', [
            'made'  => $made->pluck('title')->all(),
            'total' => $sources->count(),
        ]);
        if ($sources->isEmpty()) {
            return;
        }

        $copies = 0;
        foreach (DB::table('caregivers')->pluck('caregiver_id') as $caregiverId) {
            try {
                $copies += StarterLibrary::giveTo($caregiverId, $sources);
            } catch (\Throwable $e) {
                // One account failing shouldn't stop everyone else's.
                Log::warning('default books: copy failed', [
                    'caregiver_id' => $caregiverId,
                    'error'        => $e->getMessage(),
                ]);
            }
        }
        Log::info('default books: copies made', ['count' => $copies]);
    }

    // The copies are each family's own books now; leave them be.
    public function down(): void
    {
    }
};
