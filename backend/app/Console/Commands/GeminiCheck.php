<?php

namespace App\Console\Commands;

use App\Models\Audiobook;
use App\Services\DefaultBooks;
use App\Services\GeminiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/* Finds out why pictures aren't being made, one step at a time:
   1. is the Gemini key there, and which models are set;
   2. does a text request work (is the key valid at all);
   3. does an image request work (image models need their own quota:
      a key can do text but not images);
   4. can the picture be saved and reached by the app (storage link,
      APP_URL, and a Volume so files survive a redeploy);
   5. how many default books still have no pictures.
   Run it on the server: php artisan gemini:check  (--no-image skips 3). */
class GeminiCheck extends Command
{
    protected $signature = 'gemini:check {--no-image : Skip the test picture (it uses one image request)}';

    protected $description = 'Check the Gemini key, image generation and picture storage step by step';

    public function handle(GeminiService $gemini): int
    {
        $key = (string) config('services.gemini.key');
        $text = (string) config('services.gemini.text_model');
        $image = (string) config('services.gemini.image_model');
        $base = 'https://generativelanguage.googleapis.com/v1beta/models';

        $this->line('1. Settings');
        if ($key === '') {
            $this->error('   GEMINI_API_KEY is empty on this server. Add it in Railway > Variables.');
            return self::FAILURE;
        }
        $this->info('   GEMINI_API_KEY is set (ends in ...' . substr($key, -4) . ')');
        $this->line("   text model: {$text}   image model: {$image}");

        $this->line('2. Text request');
        $r = Http::timeout(60)->post("{$base}/{$text}:generateContent?key={$key}", [
            'contents' => [['parts' => [['text' => 'Say OK']]]],
        ]);
        if (!$r->successful()) {
            $this->error('   Failed (HTTP ' . $r->status() . '): ' . $this->why($r->json()));
            $this->line('   The key itself is not working: check it in Google AI Studio.');
            return self::FAILURE;
        }
        $this->info('   OK: the key works.');

        if (!$this->option('no-image')) {
            $this->line('3. Image request (one test picture)');
            $path = $gemini->downloadImage('A small orange kitten sleeping on a soft blue pillow');
            if ($path === null) {
                $this->error('   Failed: ' . ($gemini->imageError() ?? 'no picture came back'));
                $this->line('   Text works but images do not: the image model needs its own quota.');
                $this->line('   In Google AI Studio, check this key\'s project has billing / image quota for ' . $image . '.');
                return self::FAILURE;
            }
            $this->info("   OK: saved as {$path}");

            $this->line('4. Saving and serving pictures');
            $relative = preg_replace('#^storage/#', '', $path);
            Storage::disk('public')->exists($relative)
                ? $this->info('   The file is on disk.')
                : $this->error('   The file is NOT on disk (storage/app/public is not writable?).');
            is_link(public_path('storage')) || is_dir(public_path('storage'))
                ? $this->info('   public/storage link exists.')
                : $this->error('   public/storage link is missing: run php artisan storage:link');
            $url = rtrim((string) config('app.url'), '/') . '/' . $path;
            $this->line("   The app loads pictures from: {$url}");
            if (!str_starts_with((string) config('app.url'), 'https://')) {
                $this->warn('   APP_URL is not your https Railway address, so the app may not reach pictures.');
            }
            $this->volumeHint();
        }

        $this->line('5. Default books');
        try {
            $books = DefaultBooks::originals();
        } catch (\Throwable $e) {
            $this->warn('   Could not read the books (database not migrated?): ' . $e->getMessage());
            return self::SUCCESS;
        }
        $missing = $books->filter(fn (Audiobook $b) => $b->pages()->whereNull('image')->exists());
        $this->line("   {$books->count()} default books, {$missing->count()} still missing pictures.");
        foreach ($missing as $b) {
            $this->line("   - {$b->title}: " . $b->pages()->whereNull('image')->count() . ' pages without a picture');
        }
        if ($missing->isNotEmpty()) {
            $this->line('   Draw them now with: php artisan books:draw-defaults');
        }
        return self::SUCCESS;
    }

    private function why(?array $json): string
    {
        return (string) (data_get($json, 'error.status') . ' ' . data_get($json, 'error.message', 'no details'));
    }

    // Railway wipes files on each deploy unless storage/app/public is a Volume.
    private function volumeHint(): void
    {
        $mounts = @file_get_contents('/proc/mounts');
        if ($mounts === false) {
            return; // not Linux; nothing to check
        }
        $dir = storage_path('app/public');
        $mounted = collect(explode("\n", $mounts))
            ->contains(fn ($line) => ($parts = explode(' ', $line)) && isset($parts[1]) && str_starts_with($dir, $parts[1]) && $parts[1] !== '/');
        $mounted
            ? $this->info('   storage/app/public is on a Volume: pictures survive redeploys.')
            : $this->warn("   storage/app/public is NOT on a Volume: pictures are deleted on every redeploy. Add a Railway Volume mounted at {$dir}.");
    }
}
