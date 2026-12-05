<?php

namespace App\Console\Commands;

use App\Models\Audiobook;
use App\Services\DefaultBooks;
use App\Services\GeminiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/* Draws the pictures for the default books (DefaultBooks) with Gemini,
   then gives every family's copy the same pictures, so each book is drawn
   only once.

   Runs by itself in the background each time the server starts (see
   start.sh): it only draws pages that have no picture yet, or whose
   picture file is gone (without a Railway Volume a redeploy deletes the
   files but the database still names them). So once every book is done it
   just checks and stops, and a run cut short (a redeploy, a full image
   quota) carries on next time. --force draws every page again. About 10-15
   seconds a picture. */
class DrawDefaultBooks extends Command
{
    protected $signature = 'books:draw-defaults {--force : Draw every page again, even ones with pictures}';

    protected $description = 'Draw the default books\' missing pictures and share them with every copy';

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

        $drawn = 0;
        $failed = 0;
        foreach ($books as $book) {
            $book->load('pages');
            $todo = $book->pages->filter(fn ($p) => $this->option('force') || !self::onDisk($p->image))->values();
            if ($todo->isNotEmpty()) {
                $this->line("draw  {$book->title}: {$todo->count()} pictures ...");
                $paths = $gemini->downloadImages(
                    $todo->map(fn ($p) => $p->image_prompt ?: (string) $p->text)->all()
                );
                foreach ($todo as $i => $page) {
                    if (($paths[$i] ?? null) !== null) {
                        $page->image = $paths[$i];
                        $page->save();
                        $drawn++;
                    } else {
                        $failed++;
                    }
                }
                if ($gemini->imageError()) {
                    $this->warn('      ' . $gemini->imageError());
                }
            }

            // The cover is the first page's picture.
            $first = $book->pages->sortBy('page_number')->first(fn ($p) => self::onDisk($p->image));
            if ($first && ($this->option('force') || !self::onDisk($book->cover_image))) {
                $book->cover_image = $first->image;
                $book->save();
            }

            $copies = $this->shareWithCopies($book->fresh('pages'));
            $this->info("      {$book->title}: {$copies} copies up to date");
        }

        $this->info("Done: {$drawn} pictures drawn, {$failed} failed (they are tried again next time).");
        return self::SUCCESS;
    }

    // Whether a stored picture path ("storage/uploads/...") has its file.
    private static function onDisk(?string $path): bool
    {
        return $path !== null && $path !== ''
            && Storage::disk('public')->exists(preg_replace('#^storage/#', '', $path));
    }

    /* Copy the original's cover and page pictures onto every family's copy,
       where the copy has none or its file is gone. */
    private function shareWithCopies(Audiobook $original): int
    {
        $pictures = [];
        foreach ($original->pages as $page) {
            if (self::onDisk($page->image)) {
                $pictures[$page->page_number . ':' . ($page->branch_index ?? '-')] = $page->image;
            }
        }
        $copies = Audiobook::where('source_audiobook_id', $original->audiobook_id)->pluck('audiobook_id');
        foreach ($copies as $copyId) {
            DB::transaction(function () use ($copyId, $original, $pictures) {
                $cover = Audiobook::where('audiobook_id', $copyId)->value('cover_image');
                if (self::onDisk($original->cover_image) && !self::onDisk($cover)) {
                    Audiobook::where('audiobook_id', $copyId)->update(['cover_image' => $original->cover_image]);
                }
                foreach (DB::table('audiobook_pages')->where('audiobook_id', $copyId)->get() as $page) {
                    $image = $pictures[$page->page_number . ':' . ($page->branch_index ?? '-')] ?? null;
                    if ($image !== null && $image !== $page->image && !self::onDisk($page->image)) {
                        DB::table('audiobook_pages')->where('page_id', $page->page_id)->update(['image' => $image]);
                    }
                }
            });
        }
        return $copies->count();
    }
}
