<?php

namespace Tests\Feature;

use App\Models\Audiobook;
use App\Models\Caregiver;
use App\Models\MusicTrack;
use App\Services\DefaultBooks;
use Database\Seeders\MusicTrackSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultBooksInstallTest extends TestCase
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

    public function test_the_migration_installs_them_and_new_accounts_get_copies(): void
    {
        // A fresh database has no demo account, so a library account holds them.
        $originals = DefaultBooks::originals();
        $this->assertCount(15, $originals);
        $this->assertSame('Paige Library', Caregiver::find($originals->first()->caregiver_id)->name);
        $this->assertSame(0, DefaultBooks::install()->count()); // safe to run again

        $hari = $originals->firstWhere('title', 'Pilih Buah di Pasar');
        $this->assertSame(4, $hari->pages()->count());
        $this->assertSame(['pisang', 'tembikai', 'mangga'], $hari->pages()->where('page_number', 2)->first()->choices);
        // A split book: 4 pages, one in two versions.
        $this->assertSame(5, $originals->firstWhere('title', 'Haiwan di Zoo')->pages()->count());

        $this->postJson('/api/auth/register', [
            'name' => 'Parent', 'email' => 'parent@example.test', 'pin' => '1234',
        ])->assertOk();
        $parent = Caregiver::where('email', 'parent@example.test')->first();
        $mine = Audiobook::where('caregiver_id', $parent->caregiver_id)->pluck('title')->all();
        foreach (DefaultBooks::titles() as $title) {
            $this->assertContains($title, $mine);
        }
        $copy = Audiobook::where('caregiver_id', $parent->caregiver_id)->where('title', 'Pilih Buah di Pasar')->first();
        $this->assertSame($hari->audiobook_id, $copy->source_audiobook_id);
        $this->assertSame(4, $copy->pages()->count());
    }

    public function test_each_book_gets_the_built_in_music_that_fits(): void
    {
        $this->seed(MusicTrackSeeder::class);
        $title = fn (array $music) => MusicTrack::find(DefaultBooks::pickTrack($music))->title;
        $books = collect(DefaultBooks::catalogue())->keyBy('title');

        $this->assertSame('Relaxing Sleep Music with Soft Ambient Rain', $title($books['Bintang di Langit Malam']['music']));
        $this->assertSame('Mystery of Time', $title($books['Misteri Kotak Ajaib Atuk']['music']));
        $this->assertSame('Happy Kids Background Music', $title($books['Playtime with Aina']['music']));

        // A genre match counts for more than one shared feeling.
        MusicTrack::where('title', 'Once Upon a Time')->update(['genre' => 'Ambient & Lullaby']);
        $this->assertSame('Once Upon a Time', $title(['genres' => ['Ambient & Lullaby'], 'feel' => ['Gentle']]));
    }
}
