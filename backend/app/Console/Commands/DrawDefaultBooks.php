<?php

namespace App\Console\Commands;

use App\Jobs\GenerateAudiobookImages;
use App\Models\Audiobook;
use App\Services\DefaultBooks;
use App\Services\GeminiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/* Draws the pictures for the default books (DefaultBooks) with Gemini,
   then gives every family's copy the same pictures, so each book is drawn
   only once. Books that already have a cover are skipped unless --force.
   Takes a while: about 10-15 seconds a picture. */
class DrawDefaultBooks extends Command
{
    protected $signature = 'books:draw-defaults {--force : Draw again even if a book already has pictures}';

    protected $description = 'Draw the default books\' pictures and share them with every copy';

    public function handle(GeminiService $gemini): int
    {
        if (!$gemini->isConfigured()) {
            $this->error('Gemini is not configured (GEMINI_API_KEY).');
            return self::FAILURE;
        }
        $books = DefaultBooks::originals();
        if ($books->isEmpty()) {
            $this->warn('No default books yet. Run the migrations first.');
            return self::SUCCESS;
        }

        foreach ($books as $book) {
            if ($book->cover_image && !$this->option('force')) {
                $this->line("skip  {$book->title} (has pictures)");
            } else {
                $this->line("draw  {$book->title} ...");
                (new GenerateAudiobookImages($book->audiobook_id))->handle($gemini);
            }
            $copies = $this->shareWithCopies($book->fresh('pages'));
            $this->info("      {$copies} copies updated");
        }
        return self::SUCCESS;
    }

    // Copy the original's cover and page pictures onto every family's copy.
    private function shareWithCopies(Audiobook $original): int
    {
        $pictures = [];
        foreach ($original->pages as $page) {
            $pictures[$page->page_number . ':' . ($page->branch_index ?? '-')] = $page->image;
        }
        $copies = Audiobook::where('source_audiobook_id', $original->audiobook_id)->pluck('audiobook_id');
        foreach ($copies as $copyId) {
            DB::transaction(function () use ($copyId, $original, $pictures) {
                Audiobook::where('audiobook_id', $copyId)
                    ->whereNull('cover_image')
                    ->update(['cover_image' => $original->cover_image]);
                foreach (DB::table('audiobook_pages')->where('audiobook_id', $copyId)->whereNull('image')->get() as $page) {
                    $image = $pictures[$page->page_number . ':' . ($page->branch_index ?? '-')] ?? null;
                    if ($image !== null) {
                        DB::table('audiobook_pages')->where('page_id', $page->page_id)->update(['image' => $image]);
                    }
                }
            });
        }
        return $copies->count();
    }
}
