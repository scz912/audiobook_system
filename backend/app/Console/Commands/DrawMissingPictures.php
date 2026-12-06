<?php

namespace App\Console\Commands;

use App\Models\Audiobook;
use App\Services\GeminiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/* Finds every book with pictures missing and draws them.

   A page needs a picture when:
   - its book was made by the AI (or is a default book) and the page never
     got one - say the image credit ran out while the book was made; or
   - it had a picture but the file is gone (a redeploy without a Volume).
   Books written by hand without pictures are left as they are.

   A family's copy of a book reuses the original's pictures when they are
   there (no new drawing). A book left "processing" for over an hour (its
   picture job was lost) is drawn and made available.

   Runs on each server start (start.sh) and only draws what is missing, so
   once everything has pictures it just checks. --dry-run lists the books
   without drawing. About 10-15 seconds and one image request a picture. */
class DrawMissingPictures extends Command
{
    protected $signature = 'books:draw-missing
        {--dry-run : List the books with missing pictures, draw nothing}
        {--limit=0 : Draw at most this many books this run (0 = all)}';

    protected $description = 'Find books with missing pictures and draw them';

    public function handle(GeminiService $gemini): int
    {
        $todo = $this->booksNeedingPictures();
        if ($todo->isEmpty()) {
            $this->info('Every book has its pictures.');
            return self::SUCCESS;
        }

        $this->line("{$todo->count()} books have missing pictures:");
        foreach ($todo as [$book, $pages]) {
            $owner = \App\Models\Caregiver::where('caregiver_id', $book->caregiver_id)->value('name') ?? 'no owner';
            $this->line("  - {$book->title} ({$owner}): {$pages->count()} pages");
        }
        if ($this->option('dry-run')) {
            $this->line('Dry run: nothing drawn.');
            return self::SUCCESS;
        }
        if (!$gemini->isConfigured()) {
            $this->error('Gemini is not configured (GEMINI_API_KEY).');
            return self::FAILURE;
        }

        $limit = (int) $this->option('limit');
        $drawn = 0;
        $failed = 0;
        $books = 0;
        foreach ($todo as [$book, $pages]) {
            if ($limit > 0 && $books >= $limit) {
                break;
            }
            $books++;

            // A copy: take the original's pictures where it has them.
            $fromOriginal = $this->originalPictures($book);
            $toDraw = $pages->filter(fn ($p) => !isset($fromOriginal[self::slot($p)]))->values();
            foreach ($pages as $page) {
                if (isset($fromOriginal[self::slot($page)])) {
                    $page->image = $fromOriginal[self::slot($page)];
                    $page->save();
                }
            }

            if ($toDraw->isNotEmpty()) {
                $this->line("draw  {$book->title}: {$toDraw->count()} pictures ...");
                $paths = $gemini->downloadImages(
                    $toDraw->map(fn ($p) => $p->image_prompt ?: (string) $p->text)->all()
                );
                foreach ($toDraw as $i => $page) {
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
            } else {
                $this->line("copy  {$book->title}: pictures from the original");
            }

            $book->load('pages');
            $first = $book->pages->sortBy('page_number')->first(fn ($p) => self::onDisk($p->image));
            if ($first && !self::onDisk($book->cover_image)) {
                $book->cover_image = $first->image;
            }
            if ($book->status === 'processing') {
                $book->status = 'available';
            }
            $book->save();
        }

        $this->info("Done: {$drawn} pictures drawn, {$failed} failed (tried again next time).");
        return self::SUCCESS;
    }

    /** [book, pages that need a picture], for every book that has some. */
    private function booksNeedingPictures()
    {
        $stuck = now()->subHour();
        return Audiobook::with('pages')
            ->where(function ($q) use ($stuck) {
                $q->where('status', '!=', 'processing')
                  ->orWhereNull('status')
                  ->orWhere('updated_at', '<', $stuck);
            })
            ->orderBy('created_at')
            ->get()
            ->map(function (Audiobook $book) {
                $aiMade = $book->is_generated || $this->isDefaultBook($book) || $book->status === 'processing';
                $pages = $book->pages->filter(function ($page) use ($aiMade) {
                    if ($page->image) {
                        return !self::onDisk($page->image); // had one, file gone
                    }
                    return $aiMade && trim((string) ($page->image_prompt ?: $page->text)) !== '';
                })->values();
                return [$book, $pages];
            })
            ->filter(fn ($row) => $row[1]->isNotEmpty())
            ->values();
    }

    // Written-in default books and their copies are meant to have pictures.
    private function isDefaultBook(Audiobook $book): bool
    {
        static $titles = null;
        $titles ??= array_map('mb_strtolower', \App\Services\DefaultBooks::titles());
        return in_array(mb_strtolower((string) $book->title), $titles, true);
    }

    // The original's pictures by page slot, for a copy (empty otherwise).
    private function originalPictures(Audiobook $book): array
    {
        if (!$book->source_audiobook_id) {
            return [];
        }
        $original = Audiobook::with('pages')->find($book->source_audiobook_id);
        $out = [];
        foreach ($original?->pages ?? [] as $page) {
            if (self::onDisk($page->image)) {
                $out[self::slot($page)] = $page->image;
            }
        }
        return $out;
    }

    private static function slot($page): string
    {
        return $page->page_number . ':' . ($page->branch_index ?? '-');
    }

    private static function onDisk(?string $path): bool
    {
        return $path !== null && $path !== ''
            && Storage::disk('public')->exists(preg_replace('#^storage/#', '', $path));
    }
}
