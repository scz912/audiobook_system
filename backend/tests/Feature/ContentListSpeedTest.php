<?php

namespace Tests\Feature;

use App\Models\Audiobook;
use App\Models\Caregiver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* The book list the app opens with: marks the default books (the app keeps
   those on the phone) and loads in a few queries however many books there
   are, since every query is a trip to a far-away database. */
class ContentListSpeedTest extends TestCase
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

    public function test_the_list_marks_default_books_and_needs_few_queries(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Family', 'email' => 'fam@example.test', 'pin' => '1234',
        ])->assertOk();
        $me = Caregiver::where('email', 'fam@example.test')->first();
        $me->update(['session_token' => $token = Str::random(40), 'session_expires' => now()->addDay()]);
        Audiobook::create(['caregiver_id' => $me->caregiver_id, 'title' => 'My own story', 'visibility' => 'private']);

        DB::enableQueryLog();
        $items = $this->withToken($token)->postJson('/api/content/list')->assertOk()->json('data.items');
        $queries = count(DB::getQueryLog());

        $this->assertCount(16, $items);
        $byTitle = collect($items)->keyBy('title');
        $this->assertTrue($byTitle['Haiwan di Zoo']['is_default']);
        $this->assertFalse($byTitle['My own story']['is_default']);
        $this->assertCount(5, $byTitle['Haiwan di Zoo']['pages']);
        // Not 2 per book (32+): the session check, the list, its pages and music.
        $this->assertLessThan(12, $queries);
    }
}
