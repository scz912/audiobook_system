<?php

namespace Tests\Feature;

use App\Models\Audiobook;
use App\Models\AudiobookPage;
use App\Models\Caregiver;
use App\Services\DefaultBooks;
use App\Services\StarterLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/* Every account starts with its own copy of the default books, so no
   library opens empty. The first six starter books are retired. */
class StarterLibraryTest extends TestCase
{
    use RefreshDatabase;

    // Same constraint as AudiobookVisibilityTest: needs a throwaway MySQL database.
    protected function setUp(): void
    {
        if (($_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION')) === 'sqlite') {
            $this->markTestSkipped('Needs a throwaway MySQL database.');
        }
        parent::setUp();
    }

    private function account(string $name): Caregiver
    {
        return Caregiver::create([
            'name'            => $name,
            'email'           => Str::uuid() . '@example.test',
            'pin'             => '1234',
            'session_token'   => Str::random(40),
            'session_expires' => now('Asia/Kuala_Lumpur')->addDay(),
        ]);
    }

    private function book(Caregiver $owner, string $title, string $format = 'linear', ?string $source = null): Audiobook
    {
        $book = Audiobook::create([
            'caregiver_id'        => $owner->caregiver_id,
            'title'               => $title,
            'book_format'         => $format,
            'visibility'          => 'private',
            'status'              => 'available',
            'source_audiobook_id' => $source,
        ]);
        foreach (['One.', 'Two.'] as $i => $text) {
            AudiobookPage::create([
                'audiobook_id' => $book->audiobook_id,
                'page_number'  => $i + 1,
                'text'         => $text,
            ]);
        }
        return $book;
    }

    public function test_the_starters_are_the_fifteen_default_books(): void
    {
        $this->assertSame(DefaultBooks::titles(), StarterLibrary::sources()->pluck('title')->all());
    }

    public function test_a_new_account_gets_its_own_private_copies(): void
    {
        $this->postJson('/api/auth/register', [
            'name'  => 'New family',
            'email' => 'new@example.test',
            'pin'   => '1234',
        ])->assertOk();
        $me = Caregiver::where('email', 'new@example.test')->first();

        $mine = Audiobook::where('caregiver_id', $me->caregiver_id)->get();
        $this->assertCount(15, $mine);
        $this->assertSame(6, $mine->where('book_format', 'interactive')->count());
        foreach ($mine as $copy) {
            $this->assertSame('private', $copy->visibility);
            $this->assertNotNull($copy->source_audiobook_id);
            $this->assertSame(4, $copy->pages()->distinct()->count('page_number'));
        }
        // None of the retired starters.
        foreach (['3 Kids playing ball together', 'A tree with emotion', 'Rahsia di Sebalik Kulit Manggis'] as $old) {
            $this->assertNotContains($old, $mine->pluck('title')->all());
        }
    }

    public function test_giving_again_adds_nothing_and_skips_books_they_already_have(): void
    {
        $other = $this->account('Old family');
        // Already has one, say from an older copy.
        $this->book($other, 'Haiwan di Zoo', 'interactive');

        $this->assertSame(14, StarterLibrary::giveTo($other->caregiver_id));
        $this->assertSame(0, StarterLibrary::giveTo($other->caregiver_id));
        $this->assertSame(15, Audiobook::where('caregiver_id', $other->caregiver_id)->count());
    }

    /* No demo books: sign-up still works, and the new account still gets
       the default books (kept in a library account; see DefaultBooks). */
    public function test_no_demo_books_means_sign_up_still_works(): void
    {
        $this->postJson('/api/auth/register', [
            'name'  => 'First ever',
            'email' => 'first@example.test',
            'pin'   => '1234',
        ])->assertOk();
        $first = Caregiver::where('email', 'first@example.test')->value('caregiver_id');
        $this->assertSame(15, Audiobook::where('caregiver_id', $first)->count());
    }

    public function test_the_six_old_starters_are_removed_everywhere(): void
    {
        $demo = $this->account('Demo');
        $family = $this->account('Family');
        $old = [
            ['3 Kids playing ball together', 'linear'],
            ['Rahsia di Sebalik Kulit Manggis', 'linear'],
            ['A tree with emotion', 'linear'],
            ['Favourite Fruit', 'interactive'],
            ['favourite fruit 2', 'interactive'],
            ['My Favourite Food', 'interactive'],
        ];
        foreach ($old as [$title, $format]) {
            $original = $this->book($demo, $title, $format);
            $this->book($family, $title, $format, $original->audiobook_id); // their copy
        }
        // Not retired: a different title, and a linear book with a retired interactive title.
        $keep1 = $this->book($family, 'Favourite fruit salad', 'interactive');
        $keep2 = $this->book($family, 'Favourite fruit', 'linear');

        $this->assertSame(12, StarterLibrary::removeRetired());

        $this->assertSame(0, Audiobook::where('caregiver_id', $demo->caregiver_id)->count());
        $this->assertEqualsCanonicalizing(
            [$keep1->audiobook_id, $keep2->audiobook_id],
            Audiobook::where('caregiver_id', $family->caregiver_id)->pluck('audiobook_id')->all()
        );
        // Their pages went with them.
        $this->assertSame(0, AudiobookPage::whereNotIn('audiobook_id', Audiobook::pluck('audiobook_id'))->count());
        // The default books are untouched and still found.
        $this->assertCount(15, DefaultBooks::originals());
    }
}
