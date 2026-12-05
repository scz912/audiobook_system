<?php

namespace App\Services;

use App\Models\Audiobook;
use App\Models\MusicTrack;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* The books every account starts with, so no library opens empty: the
   default books written in DefaultBooks (15 books, many in Malay). Each
   account gets its own private copy (like "Save a copy" from the hub), so a
   family can delete or change theirs without touching anyone else's.

   The first starters (three linear and three interactive books from the
   demo account) were retired in December 2026; RETIRED names them so the
   removal migration and the default books' owner lookup can find them. */
class StarterLibrary
{
    /* The retired starters, by format and title (any letter case, either
       spelling of "favourite"). */
    public const RETIRED = [
        'linear' => [
            '3 kids playing ball together',
            'rahsia di sebalik kulit manggis',
            'a tree with emotion',
        ],
        'interactive' => [
            'favourite fruit',
            'favourite fruit 2',
            'my favourite fruit',
            'my favourite fruit 2',
            'my favourite food',
            'favourite food',
        ],
    ];

    /** The books to copy: the default books' originals. Empty if none yet. */
    public static function sources(): Collection
    {
        return DefaultBooks::originals();
    }

    /* The demo account from before the default books: whoever owns the
       oldest retired starter that is still there. Null when there is none. */
    public static function demoOwnerId(): ?string
    {
        foreach (self::RETIRED['linear'] as $title) {
            $owner = self::finished()
                ->where('audiobooks.book_format', 'linear')
                ->whereRaw('LOWER(audiobooks.title) = ?', [$title])
                ->value('audiobooks.caregiver_id');
            if ($owner !== null) {
                return $owner;
            }
        }
        return null;
    }

    /* Deletes every retired starter, in every account: the demo account's
       originals and all families' copies (pages go with them; hub posts
       sharing one go too). Returns how many books were removed. */
    public static function removeRetired(): int
    {
        $removed = 0;
        foreach (self::RETIRED as $format => $titles) {
            $books = Audiobook::query()
                ->whereIn(DB::raw('LOWER(TRIM(title))'), array_map(fn ($t) => self::normalise($t), $titles))
                ->where(function ($q) use ($format) {
                    $q->where('book_format', $format);
                    if ($format === 'linear') {
                        $q->orWhereNull('book_format'); // older books had no format
                    }
                })
                ->get();
            foreach ($books as $book) {
                $book->delete();
                $removed++;
            }
        }
        // Also the US spelling ("favorite").
        $us = array_map(fn ($t) => str_replace('favourite', 'favorite', $t), self::RETIRED['interactive']);
        foreach (Audiobook::whereIn(DB::raw('LOWER(TRIM(title))'), $us)->where('book_format', 'interactive')->get() as $book) {
            $book->delete();
            $removed++;
        }
        return $removed;
    }

    private static function normalise(string $title): string
    {
        return mb_strtolower(trim($title));
    }

    /* Give [caregiverId] a copy of each starter they don't have yet. Safe to
       run again: a book they own, already copied, or with the same title
       and format (say, from an older migration) is skipped. Returns how
       many copies were made. */
    public static function giveTo(string $caregiverId, ?Collection $sources = null): int
    {
        $made = 0;
        foreach ($sources ?? self::sources() as $book) {
            if ($book->caregiver_id === $caregiverId) {
                continue;
            }
            $has = Audiobook::where('caregiver_id', $caregiverId)
                ->where(function ($q) use ($book) {
                    $q->where('source_audiobook_id', $book->audiobook_id)
                      ->orWhere(function ($q) use ($book) {
                          $q->whereRaw('LOWER(title) = ?', [mb_strtolower($book->title)])
                            ->where('book_format', $book->book_format);
                      });
                })
                ->exists();
            if ($has) {
                continue;
            }
            self::copy($book, $caregiverId);
            $made++;
        }
        return $made;
    }

    /* A private copy of [book] for [caregiverId], pages and all. The files
       (pictures, audio) are shared: deleting a book only removes its rows. */
    public static function copy(Audiobook $book, string $caregiverId): Audiobook
    {
        return DB::transaction(function () use ($book, $caregiverId) {
            $copy = $book->replicate(['caregiver_id', 'visibility', 'source_audiobook_id']);
            $copy->audiobook_id = (string) Str::uuid();
            $copy->caregiver_id = $caregiverId;
            $copy->visibility = 'private';
            $copy->source_audiobook_id = $book->audiobook_id;
            // Keep the background music only if it's one they can use too
            // (not someone's private upload).
            if ($copy->track_id && !MusicTrack::visibleTo($caregiverId)->where('track_id', $copy->track_id)->exists()) {
                $copy->track_id = null;
            }
            $copy->save();

            $pages = DB::table('audiobook_pages')
                ->where('audiobook_id', $book->audiobook_id)
                ->get()
                ->map(function ($page) use ($copy) {
                    $row = (array) $page;
                    $row['page_id'] = (string) Str::uuid();
                    $row['audiobook_id'] = $copy->audiobook_id;
                    return $row;
                })
                ->all();
            foreach (array_chunk($pages, 200) as $chunk) {
                DB::table('audiobook_pages')->insert($chunk);
            }
            return $copy;
        });
    }

    /* Finished originals (not copies, not still making pictures), oldest
       first. Older migrations copied rows whole, so a title can have many
       rows with the same date: the oldest account's comes first. */
    private static function finished()
    {
        return Audiobook::query()
            ->select('audiobooks.*')
            ->join('caregivers', 'caregivers.caregiver_id', '=', 'audiobooks.caregiver_id')
            ->whereNull('audiobooks.source_audiobook_id')
            ->where(function ($q) {
                $q->whereNull('audiobooks.status')->orWhere('audiobooks.status', '!=', 'processing');
            })
            ->orderBy('audiobooks.created_at')
            ->orderBy('caregivers.created_at');
    }
}
