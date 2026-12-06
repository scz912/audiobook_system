<?php

namespace Tests\Feature;

use App\Models\Audiobook;
use App\Models\AudiobookPage;
use App\Models\Caregiver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DrawMissingPicturesTest extends TestCase
{
    use RefreshDatabase;

    private Caregiver $family;
    private int $calls = 0;

    // Same constraint as AudiobookVisibilityTest: needs a throwaway MySQL database.
    protected function setUp(): void
    {
        if (($_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION')) === 'sqlite') {
            $this->markTestSkipped('Needs a throwaway MySQL database.');
        }
        parent::setUp();
        Storage::fake('public');
        config(['services.gemini.key' => 'test-key']);
        // The default books from the migration are fine: give them pictures.
        foreach (AudiobookPage::all() as $page) {
            $page->update(['image' => $this->file('uploads/pages/default-' . $page->page_id . '.png')]);
        }
        Audiobook::query()->update(['cover_image' => $this->file('uploads/covers/default.png')]);

        $this->family = Caregiver::create(['name' => 'Family', 'email' => 'f@example.test', 'pin' => '1234']);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        Http::fake(['*generativelanguage.googleapis.com/*' => function () use ($png) {
            $this->calls++;
            return Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['data' => $png]]]]]]]);
        }]);
    }

    // A picture file that exists, returned as the path the app stores.
    private function file(string $path): string
    {
        Storage::disk('public')->put($path, 'x');
        return 'storage/' . $path;
    }

    private function book(string $title, array $pageImages, array $extra = []): Audiobook
    {
        $book = Audiobook::create($extra + [
            'caregiver_id' => $this->family->caregiver_id,
            'title'        => $title,
            'visibility'   => 'private',
            'status'       => 'available',
        ]);
        foreach ($pageImages as $i => $image) {
            $book->pages()->create(['page_number' => $i + 1, 'text' => "Page $i.", 'image' => $image]);
        }
        return $book;
    }

    public function test_draws_what_is_missing_and_leaves_the_rest(): void
    {
        $ai = $this->book('AI story', [null, null], ['is_generated' => true]);           // credit ran out
        $lost = $this->book('Lost files', ['storage/uploads/pages/gone.png', null]);      // file gone; 2nd page by design
        $hand = $this->book('Hand written', [null, null]);                                // no pictures by design
        $done = $this->book('All fine', [$this->file('uploads/pages/ok.png')], ['is_generated' => true]);
        $stuck = $this->book('Stuck', [null], ['is_generated' => true, 'status' => 'processing']);
        Audiobook::where('audiobook_id', $stuck->audiobook_id)->update(['updated_at' => now()->subHours(3)]);
        $busy = $this->book('Still making', [null], ['is_generated' => true, 'status' => 'processing']);

        $this->artisan('books:draw-missing --dry-run')->assertSuccessful();
        $this->assertSame(0, $this->calls);

        $this->artisan('books:draw-missing')->assertSuccessful();
        $this->assertSame(4, $this->calls); // 2 + 1 + 1

        $onDisk = fn ($path) => $path && Storage::disk('public')->exists(substr($path, 8));
        $this->assertTrue($onDisk($ai->fresh()->cover_image));
        $this->assertSame(0, $ai->pages()->whereNull('image')->count());
        $this->assertTrue($onDisk($lost->pages()->where('page_number', 1)->value('image')));
        $this->assertNull($lost->pages()->where('page_number', 2)->value('image'));
        $this->assertSame(2, $hand->pages()->whereNull('image')->count());
        $this->assertSame('storage/uploads/pages/ok.png', $done->pages()->value('image'));
        $this->assertSame('available', $stuck->fresh()->status);
        $this->assertNotNull($stuck->pages()->value('image'));
        $this->assertNull($busy->pages()->value('image'));

        // Next start: nothing left to draw.
        $this->calls = 0;
        $this->artisan('books:draw-missing')->assertSuccessful();
        $this->assertSame(0, $this->calls);
    }

    public function test_a_copy_reuses_its_originals_pictures(): void
    {
        $original = $this->book('Shared', [$this->file('uploads/pages/a.png'), $this->file('uploads/pages/b.png')],
            ['is_generated' => true]);
        $copy = $this->book('Shared', ['storage/uploads/pages/lost.png', null],
            ['is_generated' => true, 'source_audiobook_id' => $original->audiobook_id]);

        $this->artisan('books:draw-missing')->assertSuccessful();

        $this->assertSame(0, $this->calls);
        $this->assertSame(
            ['storage/uploads/pages/a.png', 'storage/uploads/pages/b.png'],
            $copy->pages()->orderBy('page_number')->pluck('image')->all()
        );
        $this->assertSame('storage/uploads/pages/a.png', $copy->fresh()->cover_image);
    }
}
