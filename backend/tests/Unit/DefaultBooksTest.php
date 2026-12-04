<?php

namespace Tests\Unit;

use App\Services\DefaultBooks;
use PHPUnit\Framework\TestCase;

/* The written-in default books follow the app's rules: the mix asked for,
   sentences per page by difficulty, and the interactive layout. */
class DefaultBooksTest extends TestCase
{
    private function books(): array
    {
        return DefaultBooks::catalogue();
    }

    public function test_seven_easy_five_medium_three_hard_with_more_malay(): void
    {
        $books = $this->books();
        $this->assertCount(15, $books);
        $by = fn (string $field) => array_count_values(array_column($books, $field));

        $this->assertSame(['easy' => 7, 'medium' => 5, 'hard' => 3], $by('difficulty'));
        $languages = $by('language');
        $this->assertGreaterThan($languages['en'], $languages['ms']);
        $this->assertSame(9, $languages['ms']);

        // Malay books of both kinds.
        $malay = array_filter($books, fn ($b) => $b['language'] === 'ms');
        $this->assertContains('linear', array_column($malay, 'format'));
        $this->assertContains('interactive', array_column($malay, 'format'));
        $this->assertCount(15, array_unique(DefaultBooks::titles()));
    }

    public function test_every_book_is_four_pages_with_one_question_if_interactive(): void
    {
        foreach ($this->books() as $book) {
            $this->assertCount(4, $book['pages'], $book['title']);
            $questions = count(array_filter($book['pages'], fn ($p) => isset($p['choices'])));
            $this->assertSame($book['format'] === 'interactive' ? 1 : 0, $questions, $book['title']);
        }
        // Both kinds of question are used.
        $splits = array_filter($this->books(), fn ($b) => in_array(true, array_column($b['pages'], 'split'), true));
        $this->assertCount(3, $splits);
    }

    public function test_sentences_per_page_follow_the_difficulty(): void
    {
        foreach ($this->books() as $book) {
            [$min, $max] = DefaultBooks::sentencesFor($book['difficulty']);
            foreach ($book['pages'] as $i => $page) {
                foreach ($page['branches'] ?? [$page['text']] as $text) {
                    $n = DefaultBooks::countSentences($text);
                    $this->assertTrue(
                        $n >= $min && $n <= $max,
                        "{$book['title']} page " . ($i + 1) . " has $n sentences: $text"
                    );
                }
            }
        }
    }

    public function test_interactive_books_keep_the_question_and_answer_layout(): void
    {
        foreach ($this->books() as $book) {
            $pages = $book['pages'];
            $questions = array_filter($pages, fn ($p) => isset($p['choices']));
            if ($book['format'] === 'linear') {
                $this->assertSame([], $questions, $book['title']);
                foreach ($pages as $p) {
                    $this->assertStringNotContainsString('{choice}', $p['text']);
                }
                continue;
            }

            $this->assertNotEmpty($questions, $book['title']);
            $this->assertLessThanOrEqual(intdiv(count($pages), 4), count($questions), $book['title']);
            foreach ($pages as $i => $p) {
                if (!isset($p['choices'])) {
                    continue;
                }
                $next = $pages[$i + 1] ?? null;
                $this->assertNotNull($next, "{$book['title']}: a question can't be the last page");
                $this->assertArrayNotHasKey('choices', $next, "{$book['title']}: two questions in a row");
                if ($p['split'] ?? false) {
                    $this->assertCount(2, $p['choices'], $book['title']);
                    $this->assertCount(2, $next['branches'], $book['title']);
                } else {
                    $this->assertGreaterThanOrEqual(2, count($p['choices']));
                    $this->assertLessThanOrEqual(3, count($p['choices']));
                    $this->assertSame(1, substr_count($next['text'], '{choice}'), "{$book['title']} page " . ($i + 2));
                }
            }
        }
    }

    public function test_rows_number_split_versions_and_describe_each_picture(): void
    {
        $book = collect($this->books())->firstWhere('title', 'Haiwan di Zoo');
        $rows = DefaultBooks::rows($book);

        $this->assertCount(5, $rows); // 4 pages, one of them in two versions
        $split = array_values(array_filter($rows, fn ($r) => $r['page_number'] === 3));
        $this->assertSame([0, 1], array_column($split, 'branch_index'));
        $this->assertTrue($rows[1]['is_split']);
        $this->assertSame(['gajah', 'penguin'], $rows[1]['choices']);
        foreach ($rows as $row) {
            $this->assertStringContainsString('Danial', $row['image_prompt']);
        }

        // An answer page's picture never shows the {choice} token.
        foreach (DefaultBooks::rows(collect($this->books())->firstWhere('title', 'Pilih Buah di Pasar')) as $row) {
            $this->assertStringNotContainsString('{choice}', $row['image_prompt']);
        }
    }
}
