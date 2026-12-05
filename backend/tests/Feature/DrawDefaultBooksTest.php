<?php

namespace Tests\Feature;

use App\Models\Audiobook;
use App\Models\Caregiver;
use App\Services\DefaultBooks;
use App\Services\StarterLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DrawDefaultBooksTest extends TestCase
{
    use RefreshDatabase;

    // Same constraint as AudiobookVisibilityTest: needs a throwaway MySQL database.
    protected function setUp(): void
    {
        if (($_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION')) === 'sqlite') {
            $this->markTestSkipped('Needs a throwaway MySQL database.');
        }
        parent::setUp();
        Storage::fake('public');
        config(['services.gemini.key' => 'test-key']);
    }

    private function family(): Caregiver
    {
        $family = Caregiver::create(['name' => 'Family', 'email' => 'f@example.test', 'pin' => '1234']);
        StarterLibrary::giveTo($family->caregiver_id, DefaultBooks::originals());
        return $family;
    }

    // A 1x1 PNG, as Gemini's image reply carries it.
    private function fakeImages(int &$calls, bool &$fail = false): void
    {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        Http::fake(['*generativelanguage.googleapis.com/*' => function () use (&$calls, &$fail, $png) {
            $calls++;
            return $fail
                ? Http::response(['error' => ['message' => 'quota']], 429)
                : Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['data' => $png]]]]]]]);
        }]);
    }

    public function test_draws_every_missing_picture_and_shares_it_with_copies(): void
    {
        $family = $this->family();
        $calls = 0;
        $fail = false;
        $this->fakeImages($calls, $fail);

        $this->artisan('books:draw-defaults')->assertSuccessful();

        $pages = DefaultBooks::originals()->sum(fn ($b) => $b->pages()->count());
        $this->assertSame($pages, $calls); // one picture per page, 63 in all
        foreach (DefaultBooks::originals() as $book) {
            $this->assertNotNull($book->cover_image, $book->title);
            $this->assertSame(0, $book->pages()->whereNull('image')->count(), $book->title);
        }
        $copy = Audiobook::where('caregiver_id', $family->caregiver_id)->where('title', 'Haiwan di Zoo')->first();
        $original = DefaultBooks::originals()->firstWhere('title', 'Haiwan di Zoo');
        $this->assertSame($original->cover_image, $copy->cover_image);
        $this->assertSame(0, $copy->pages()->whereNull('image')->count());

        // Run again (the next server start): nothing left to draw.
        $calls = 0;
        $this->artisan('books:draw-defaults')->assertSuccessful();
        $this->assertSame(0, $calls);
    }

    /* Without a Volume a redeploy deletes the picture files but the
       database still names them: the next start draws them again, and the
       families' copies get the new ones. */
    public function test_pictures_whose_files_are_gone_are_drawn_again(): void
    {
        $family = $this->family();
        $calls = 0;
        $fail = false;
        $this->fakeImages($calls, $fail);
        $this->artisan('books:draw-defaults')->assertSuccessful();

        Storage::disk('public')->deleteDirectory('uploads'); // the redeploy
        $calls = 0;
        $this->artisan('books:draw-defaults')->assertSuccessful();

        $this->assertSame(DefaultBooks::originals()->sum(fn ($b) => $b->pages()->count()), $calls);
        $copy = Audiobook::where('caregiver_id', $family->caregiver_id)->where('title', 'Rutin Pagi Ali')->first();
        $onDisk = fn (?string $path) => $path && Storage::disk('public')->exists(substr($path, strlen('storage/')));
        $this->assertTrue($onDisk($copy->cover_image));
        foreach ($copy->pages as $page) {
            $this->assertTrue($onDisk($page->image), "page {$page->page_number}");
        }
    }

    public function test_a_failed_run_is_finished_next_time(): void
    {
        $this->family();
        $calls = 0;
        $fail = true; // e.g. the image quota is used up
        $this->fakeImages($calls, $fail);
        $this->artisan('books:draw-defaults')->assertSuccessful();
        $this->assertNull(DefaultBooks::originals()->first()->cover_image);

        $fail = false;
        $this->artisan('books:draw-defaults')->assertSuccessful();
        $this->assertNotNull(DefaultBooks::originals()->first()->cover_image);
    }
}
