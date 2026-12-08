<?php

namespace App\Services;

use App\Models\Audiobook;
use App\Models\AudiobookPage;
use App\Models\Caregiver;
use App\Models\MusicTrack;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* More books every account starts with, written here so they don't need
   the AI: 7 easy, 5 medium and 3 hard; 9 in Malay and 6 in English; 9
   normal (linear) and 6 interactive. Every book is 4 pages, so each
   interactive one asks one question (3 with an answer page, 3 split).

   Sentences per page follow the difficulty, as for AI books: easy 1,
   medium 2, hard 3. Interactive books keep the app's layout: a question
   page (2-3 choices) is followed by its answer page, which says the
   child's pick where {choice} is; a "split" question has exactly 2 choices
   and is followed by two versions of the next page, one per choice. At
   most one question per 4 pages.

   Each book names the music it wants (genres and feelings); the built-in
   background track that fits best is chosen when the book is installed.

   install() makes the originals in the demo account (or a library account
   if there is none), and StarterLibrary copies them to every family.
   Pictures are drawn afterwards with `php artisan books:draw-defaults`. */
class DefaultBooks
{
    /* What each page is.
       ['text' => ...]                                    a story page
       ['text' => ..., 'choices' => [...]]               a question page
       ['text' => ..., 'choices' => [a, b], 'split' => true]  a split question
       ['branches' => [text for a, text for b]]           the page after a split */
    public static function catalogue(): array
    {
        return [
            // ---------------- Easy: one sentence a page ----------------
            [
                'title' => 'Rutin Pagi Ali', 'language' => 'ms', 'difficulty' => 'easy', 'format' => 'linear',
                'topic' => 'Rutin pagi', 'category' => 'Daily Life', 'tags' => 'rutin,pagi,kebersihan', 'age' => '4-6',
                'look' => 'A cheerful Malaysian boy named Ali, about 6, short black hair, blue pyjamas or school uniform',
                'music' => ['genres' => ['Acoustic', 'Pop'], 'feel' => ['Happy', 'Gentle', 'Playful']],
                'pages' => [
                    ['text' => 'Ali bangun dari katil apabila jam loceng berbunyi.'],
                    ['text' => 'Ali memberus gigi dan mencuci muka dengan air yang sejuk.'],
                    ['text' => 'Ali memakai baju sekolah lalu makan roti bersama ibu.'],
                    ['text' => 'Ali tersenyum kerana dia sudah bersedia ke sekolah.'],
                ],
            ],
            [
                'title' => 'Kucing Comel Bernama Oren', 'language' => 'ms', 'difficulty' => 'easy', 'format' => 'linear',
                'topic' => 'Kucing peliharaan', 'category' => 'Animals', 'tags' => 'kucing,haiwan,peliharaan', 'age' => '4-6',
                'look' => 'A small fluffy orange kitten named Oren with big green eyes, in a cosy Malaysian home',
                'music' => ['genres' => ['Acoustic', 'Pop'], 'feel' => ['Playful', 'Whimsical', 'Gentle']],
                'pages' => [
                    ['text' => 'Oren ialah seekor kucing kecil berwarna jingga.'],
                    ['text' => 'Pada waktu pagi, Oren makan ikan di dalam mangkuknya.'],
                    ['text' => 'Oren bermain dengan bola benang berwarna merah.'],
                    ['text' => 'Apabila penat, Oren tidur di atas bantal sambil berdengkur.'],
                ],
            ],
            [
                'title' => 'Bath Time Bubbles', 'language' => 'en', 'difficulty' => 'easy', 'format' => 'linear',
                'topic' => 'Bath time', 'category' => 'Daily Life', 'tags' => 'bath,routine,senses', 'age' => '4-6',
                'look' => 'A little girl named Maya, about 5, curly brown hair, a yellow rubber duck, soft pastel bathroom',
                'music' => ['genres' => ['Ambient & Lullaby', 'Classical & Cinematic'], 'feel' => ['Calm', 'Gentle', 'Soothing']],
                'pages' => [
                    ['text' => 'Maya puts her yellow toy duck into the warm bath.'],
                    ['text' => 'Mum adds bubbles that look like little white clouds.'],
                    ['text' => 'Maya pops the bubbles one by one with her finger.'],
                    ['text' => 'Maya wraps herself in a big fluffy towel and feels cosy.'],
                ],
            ],
            [
                'title' => 'Rainy Day Indoors', 'language' => 'en', 'difficulty' => 'easy', 'format' => 'linear',
                'topic' => 'A rainy day at home', 'category' => 'Feelings', 'tags' => 'rain,home,calm', 'age' => '4-6',
                'look' => 'A boy named Sam, about 6, red jumper, his kind dad with glasses, a warm living room with rain on the window',
                'music' => ['genres' => ['Ambient & Lullaby', 'Nature'], 'feel' => ['Calm', 'Peaceful', 'Relaxing']],
                'pages' => [
                    ['text' => 'Rain taps gently on the window, so Sam plays inside today.'],
                    ['text' => 'Sam builds a tall tower with his wooden blocks.'],
                    ['text' => 'Dad makes warm cocoa for both of them.'],
                    ['text' => 'Sam listens to the soft rain and feels calm.'],
                ],
            ],
            [
                'title' => 'Pilih Buah di Pasar', 'language' => 'ms', 'difficulty' => 'easy', 'format' => 'interactive',
                'topic' => 'Membeli buah di pasar', 'category' => 'Food', 'tags' => 'buah,pasar,makanan', 'age' => '4-6',
                'look' => 'A Malaysian girl named Mira, about 6, pink baju kurung and a small basket, with her father at a colourful morning market',
                'music' => ['genres' => ['Acoustic', 'Folk & World'], 'feel' => ['Happy', 'Playful', 'Upbeat']],
                'pages' => [
                    ['text' => 'Mira pergi ke pasar bersama ayahnya untuk membeli buah.'],
                    ['text' => 'Buah apakah yang Mira mahu beli?', 'choices' => ['pisang', 'tembikai', 'mangga']],
                    ['text' => 'Mira memilih {choice} dan memasukkannya ke dalam bakul.'],
                    ['text' => 'Mira pulang ke rumah bersama ayah dengan gembira.'],
                ],
            ],
            [
                'title' => 'Haiwan di Zoo', 'language' => 'ms', 'difficulty' => 'easy', 'format' => 'interactive',
                'topic' => 'Lawatan ke zoo', 'category' => 'Animals', 'tags' => 'zoo,haiwan,lawatan', 'age' => '4-6',
                'look' => 'A Malaysian boy named Danial, about 6, green cap and white school shirt, on a class trip to a sunny zoo',
                'music' => ['genres' => ['Pop', 'Acoustic'], 'feel' => ['Curious', 'Playful', 'Imaginative']],
                'pages' => [
                    ['text' => 'Hari ini, Danial melawat zoo bersama kelasnya.'],
                    ['text' => 'Haiwan apakah yang Danial mahu lihat dahulu?', 'choices' => ['gajah', 'penguin'], 'split' => true],
                    ['branches' => [
                        'Danial melambai kepada gajah yang sedang menyembur air.',
                        'Danial ketawa melihat penguin yang berjalan terkedek-kedek.',
                    ]],
                    ['text' => 'Danial tidur di dalam bas sambil tersenyum.'],
                ],
            ],
            [
                'title' => 'Playtime with Aina', 'language' => 'en', 'difficulty' => 'easy', 'format' => 'interactive',
                'topic' => 'Taking turns with a friend', 'category' => 'Friendship', 'tags' => 'sharing,friends,play', 'age' => '4-6',
                'look' => 'A boy named Leo, about 6, blue t-shirt, and his friend Aina, a girl with a purple headscarf, in a bright playroom',
                'music' => ['genres' => ['Pop', 'Electronic'], 'feel' => ['Happy', 'Upbeat', 'Playful']],
                'pages' => [
                    ['text' => 'Leo goes to the playroom, and his friend Aina is playing with the train.'],
                    ['text' => 'Leo wants a turn too, so what does he do?', 'choices' => ['ask nicely', 'wait and watch'], 'split' => true],
                    ['branches' => [
                        'Leo asks Aina nicely for a turn, and she shares the train.',
                        'Leo waits quietly, and soon Aina gives him a turn.',
                    ]],
                    ['text' => 'The two friends take turns and laugh together.'],
                ],
            ],

            // ---------------- Medium: two sentences a page ----------------
            [
                'title' => 'Hari Raya di Kampung', 'language' => 'ms', 'difficulty' => 'medium', 'format' => 'linear',
                'topic' => 'Menyambut Hari Raya', 'category' => 'Culture', 'tags' => 'hari raya,keluarga,kampung', 'age' => '7-9',
                'look' => 'A Malaysian boy named Aiman, about 8, green baju Melayu, his kind grandmother, a wooden kampung house with pelita lights',
                'music' => ['genres' => ['Folk & World', 'Acoustic'], 'feel' => ['Happy', 'Gentle', 'Playful']],
                'pages' => [
                    ['text' => 'Esok ialah Hari Raya, jadi keluarga Aiman pulang ke kampung. Nenek menyambut mereka dan memeluk Aiman dengan erat.'],
                    ['text' => 'Pagi Hari Raya, Aiman memakai baju Melayu berwarna hijau. Dia bersalam dengan Atuk dan Nenek sambil memohon maaf.'],
                    ['text' => 'Ramai saudara datang ke rumah, dan suasana menjadi bising. Aiman pergi ke bilik yang tenang untuk berehat sebentar.'],
                    ['text' => 'Selepas berehat, Aiman makan ketupat dan rendang. Hari Raya itu sangat menggembirakan.'],
                ],
            ],
            [
                'title' => 'Bintang di Langit Malam', 'language' => 'ms', 'difficulty' => 'medium', 'format' => 'linear',
                'topic' => 'Waktu tidur', 'category' => 'Bedtime', 'tags' => 'tidur,bintang,tenang', 'age' => '7-9',
                'look' => 'A Malaysian girl named Sofia, about 8, long black hair in a braid, star-print pyjamas, her gentle mother, a cosy bedroom at night',
                'music' => ['genres' => ['Ambient & Lullaby', 'Classical & Cinematic'], 'feel' => ['Calm', 'Soothing', 'Peaceful', 'Relaxing']],
                'pages' => [
                    ['text' => 'Malam sudah tiba, dan langit menjadi gelap. Sofia duduk di tepi tingkap biliknya.'],
                    ['text' => 'Sofia nampak bintang-bintang kecil berkelip dengan lembut. Ibu datang dan mengira bintang bersamanya.'],
                    ['text' => 'Sofia menarik nafas dalam-dalam dengan perlahan. Badannya terasa tenang dan ringan.'],
                    ['text' => 'Ibu menyelimutkan Sofia dengan selimut yang lembut. Selamat malam, bintang-bintang kecil.'],
                ],
            ],
            [
                'title' => 'The Lost Red Balloon', 'language' => 'en', 'difficulty' => 'medium', 'format' => 'linear',
                'topic' => 'Losing something and staying calm', 'category' => 'Feelings', 'tags' => 'feelings,calm,park', 'age' => '7-9',
                'look' => 'A girl named Nora, about 7, short black hair and a yellow raincoat, her tall dad, a green park with a shiny red balloon',
                'music' => ['genres' => ['Classical & Cinematic', 'Acoustic'], 'feel' => ['Gentle', 'Whimsical', 'Imaginative']],
                'pages' => [
                    ['text' => 'Nora had a shiny red balloon from the fair. A gentle wind blew, and the string slipped out of her fingers.'],
                    ['text' => 'The balloon floated up past the tall trees. Nora felt sad and a little worried.'],
                    ['text' => 'Nora took three slow breaths with her dad. Her body began to feel calmer.'],
                    ['text' => 'On the way home, they bought a small yellow balloon. This time, Nora tied it to her wrist.'],
                ],
            ],
            [
                'title' => 'Pengembaraan di Hutan', 'language' => 'ms', 'difficulty' => 'medium', 'format' => 'interactive',
                'topic' => 'Berjalan di hutan', 'category' => 'Adventure', 'tags' => 'hutan,alam,pengembaraan', 'age' => '7-9',
                'look' => 'A Malaysian boy named Amir, about 8, orange t-shirt and a small backpack, with his older brother, in a green rainforest',
                'music' => ['genres' => ['Classical & Cinematic', 'Nature'], 'feel' => ['Adventurous', 'Curious', 'Mysterious']],
                'pages' => [
                    ['text' => 'Hari ini, Amir dan abangnya berjalan di hutan. Mereka membawa beg, air dan peta.'],
                    ['text' => 'Mereka tiba di sebuah simpang. Jalan manakah yang mereka mahu ikut?', 'choices' => ['ke sungai', 'ke bukit'], 'split' => true],
                    ['branches' => [
                        'Mereka berjalan ke sungai yang jernih. Amir merendam kakinya di dalam air yang sejuk.',
                        'Mereka mendaki sebuah bukit yang kecil. Dari atas bukit, Amir nampak seluruh hutan.',
                    ]],
                    ['text' => 'Matahari mula turun, jadi mereka pulang ke rumah. Amir melukis semua yang dia nampak di hutan.'],
                ],
            ],
            [
                'title' => 'Making a Sandwich', 'language' => 'en', 'difficulty' => 'medium', 'format' => 'interactive',
                'topic' => 'Making a snack step by step', 'category' => 'Food', 'tags' => 'food,kitchen,steps', 'age' => '7-9',
                'look' => 'A boy named Ethan, about 8, freckles and a green apron, in a bright tidy kitchen',
                'music' => ['genres' => ['Acoustic', 'Jazz'], 'feel' => ['Happy', 'Playful', 'Gentle']],
                'pages' => [
                    ['text' => 'Ethan feels hungry after school. He washes his hands and takes out two slices of bread.'],
                    ['text' => 'Ethan opens the fridge and looks inside. What does he put on his bread?', 'choices' => ['jam', 'cheese spread', 'peanut butter']],
                    ['text' => 'Ethan spreads {choice} on the bread carefully. Then he cuts the sandwich into two triangles.'],
                    ['text' => 'Ethan eats his sandwich at the table. He feels proud that he made it himself.'],
                ],
            ],

            // ---------------- Hard: three sentences a page ----------------
            [
                'title' => 'Hari Pertama di Sekolah Baharu', 'language' => 'ms', 'difficulty' => 'hard', 'format' => 'linear',
                'topic' => 'Hari pertama di sekolah', 'category' => 'School', 'tags' => 'sekolah,kawan,perasaan', 'age' => '10-12',
                'look' => 'A Malaysian girl named Hana, about 10, white school baju kurung and blue headscarf, soft grey ear defenders, a bright classroom',
                'music' => ['genres' => ['Classical & Cinematic', 'Ambient & Lullaby'], 'feel' => ['Calm', 'Gentle', 'Peaceful']],
                'pages' => [
                    ['text' => 'Hari ini ialah hari pertama Hana di sekolah baharu. Perutnya terasa seperti ada rama-rama kecil. Itu perasaan biasa apabila kita mencuba sesuatu yang baharu.'],
                    ['text' => 'Cikgu Salmah menyambut Hana dan menunjukkan mejanya yang berlabel nama. Kelas itu agak bising kerana ramai murid bercakap. Hana memakai penutup telinganya, dan bunyi itu menjadi lebih selesa.'],
                    ['text' => 'Pada waktu rehat, seorang murid bernama Lina duduk di sebelah Hana. Lina bertanya sama ada Hana suka melukis. Mereka berkongsi buku lukisan dan berbual tentang haiwan kegemaran.'],
                    ['text' => 'Tepat pukul satu, Ibu sudah menunggu di pintu pagar. Hana menceritakan tentang kawan baharunya, Lina. Hana tidak sabar untuk ke sekolah lagi esok.'],
                ],
            ],
            [
                'title' => "The Lighthouse Keeper's Helper", 'language' => 'en', 'difficulty' => 'hard', 'format' => 'linear',
                'topic' => 'Being brave and careful', 'category' => 'Adventure', 'tags' => 'lighthouse,sea,brave', 'age' => '10-12',
                'look' => 'A boy named Kai, about 10, navy raincoat, and his white-bearded grandfather, a tall white lighthouse by a stormy sea',
                'music' => ['genres' => ['Classical & Cinematic', 'Folk & World'], 'feel' => ['Imaginative', 'Adventurous', 'Gentle']],
                'pages' => [
                    ['text' => 'Kai lived with his grandfather beside a tall white lighthouse. One stormy evening, Grandpa hurt his knee and could not climb the stairs. He asked Kai to switch on the light for the ships.'],
                    ['text' => 'Kai counted the steps as he climbed, one by one. There were exactly one hundred and twenty steps. Counting helped him stay calm while the wind howled outside.'],
                    ['text' => "At the top, Kai followed Grandpa's checklist carefully. The lamp hummed, and a bright beam swept across the dark sea. Far away, a small fishing boat turned safely around the rocks."],
                    ['text' => 'Grandpa hugged Kai and thanked him for being so brave and careful. The storm was quieter now, and the sea was calm. Kai fell asleep knowing the ships were safe tonight.'],
                ],
            ],
            [
                'title' => 'Misteri Kotak Ajaib Atuk', 'language' => 'ms', 'difficulty' => 'hard', 'format' => 'interactive',
                'topic' => 'Mencari kunci kotak lama', 'category' => 'Mystery', 'tags' => 'misteri,petunjuk,keluarga', 'age' => '10-12',
                'look' => 'A Malaysian girl named Zara, about 10, yellow t-shirt and two ponytails, her smiling grandfather with a white songkok, an old kampung house',
                'music' => ['genres' => ['Classical & Cinematic', 'Folk & World'], 'feel' => ['Mysterious', 'Curious', 'Adventurous']],
                'pages' => [
                    ['text' => 'Pada hari Sabtu, Zara menjumpai sebuah kotak kayu lama di stor rumah Atuk. Kotak itu dikunci dengan mangga kecil berwarna emas. Atuk berkata kuncinya disembunyikan di sekitar rumah.'],
                    ['text' => 'Petunjuknya berbunyi, "Aku ada di tempat yang sejuk dan menyimpan makanan." Zara berfikir dengan tenang dan perlahan. Di manakah Zara mahu mencari kunci itu?', 'choices' => ['peti sejuk', 'almari dapur', 'tempayan air']],
                    ['text' => 'Zara membuka {choice} dengan berhati-hati. Di situ, ada sebatang kunci kecil yang berkilat. Zara berasa sangat gembira kerana menjumpainya.'],
                    ['text' => 'Zara memasukkan kunci ke dalam mangga, dan kotak itu pun terbuka. Di dalamnya ada gambar-gambar lama Atuk semasa kecil. Atuk bercerita tentang zaman kanak-kanaknya, dan Zara mendengar dengan gembira.'],
                ],
            ],
        ];
    }

    /** Titles of every default book. */
    public static function titles(): array
    {
        return array_column(self::catalogue(), 'title');
    }

    // Whether [title] is one of the default books' (any letter case).
    public static function isDefaultTitle(?string $title): bool
    {
        static $titles = null;
        $titles ??= array_map('mb_strtolower', self::titles());
        return $title !== null && in_array(mb_strtolower(trim($title)), $titles, true);
    }

    /* Makes each default book (pages and all) in the library account, if it
       isn't there yet. Returns the books made. */
    public static function install(): Collection
    {
        $owner = self::ownerId();
        $made = collect();
        foreach (self::catalogue() as $spec) {
            $exists = Audiobook::where('caregiver_id', $owner)
                ->whereNull('source_audiobook_id')
                ->whereRaw('LOWER(title) = ?', [mb_strtolower($spec['title'])])
                ->exists();
            if (!$exists) {
                $made->push(self::create($spec, $owner));
            }
        }
        return $made;
    }

    // The default books' originals (the ones StarterLibrary copies from).
    public static function originals(): Collection
    {
        $owner = self::ownerId(false);
        if ($owner === null) {
            return collect();
        }
        $titles = array_map('mb_strtolower', self::titles());
        return Audiobook::where('caregiver_id', $owner)
            ->whereNull('source_audiobook_id')
            ->get()
            ->filter(fn (Audiobook $b) => in_array(mb_strtolower($b->title), $titles, true))
            ->sortBy(fn (Audiobook $b) => array_search(mb_strtolower($b->title), $titles, true))
            ->values();
    }

    // How many sentences a page of this difficulty should have.
    public static function sentencesFor(string $difficulty): array
    {
        return match ($difficulty) {
            'easy'   => [1, 1],
            'medium' => [2, 2],
            default  => [3, 6],
        };
    }

    // Sentences in [text]: ends of sentences, counting one inside quotes too.
    public static function countSentences(string $text): int
    {
        return preg_match_all('/[.!?]+["\x{201D}]?(?=\s|$)/u', trim($text));
    }

    /* The built-in track that suits [music] best: 2 points for a wanted
       genre, 1 for each wanted feeling it carries. On a tie, the track whose
       feelings are more of the wanted ones (fewer others) wins. */
    public static function pickTrack(array $music): ?string
    {
        $best = null;
        $top = -1.0;
        foreach (MusicTrack::whereNull('caregiver_id')->where('status', 'active')->orderBy('title')->get() as $track) {
            $tags = $track->tagsArray();
            $shared = count(array_intersect($tags, $music['feel'] ?? []));
            $score = (in_array($track->genre, $music['genres'] ?? [], true) ? 2 : 0)
                + $shared
                + ($tags ? 0.5 * $shared / count($tags) : 0);
            if ($score > $top) {
                $top = $score;
                $best = $track->track_id;
            }
        }
        return $best;
    }

    // ---- Making a book ----

    private static function create(array $spec, string $owner): Audiobook
    {
        return DB::transaction(function () use ($spec, $owner) {
            $rows = self::rows($spec);
            $book = Audiobook::create([
                'caregiver_id'     => $owner,
                'title'            => $spec['title'],
                'author'           => null, // no author line in the player
                'topic'            => $spec['topic'],
                'category'         => $spec['category'],
                'difficulty'       => $spec['difficulty'],
                'type'             => 'Text',
                'book_format'      => $spec['format'],
                'content_text'     => implode("\n\n", array_unique(array_column($rows, 'text'))),
                'language'         => $spec['language'],
                'age_group'        => $spec['age'],
                'tags'             => $spec['tags'],
                'is_generated'     => false,
                'is_user_uploaded' => false,
                'status'           => 'available',
                'visibility'       => 'private',
                'track_id'         => self::pickTrack($spec['music']),
                'bgm_volume'       => 30,
            ]);
            foreach ($rows as $row) {
                $book->pages()->create($row);
            }
            return $book;
        });
    }

    // The page rows to save, with a picture description for each.
    public static function rows(array $spec): array
    {
        $look = $spec['look'];
        $prompt = fn (string $text) => "{$look}. Scene: " . trim(str_replace(AudiobookPage::CHOICE_TOKEN, 'it', $text));
        $rows = [];
        foreach ($spec['pages'] as $i => $page) {
            $n = $i + 1;
            if (isset($page['branches'])) {
                foreach (array_values($page['branches']) as $b => $text) {
                    $rows[] = [
                        'page_number' => $n, 'text' => $text, 'choices' => null,
                        'is_split' => false, 'branch_index' => $b, 'image_prompt' => $prompt($text),
                    ];
                }
                continue;
            }
            $rows[] = [
                'page_number'  => $n,
                'text'         => $page['text'],
                'choices'      => $page['choices'] ?? null,
                'is_split'     => (bool) ($page['split'] ?? false),
                'branch_index' => null,
                'image_prompt' => $prompt($page['text']),
            ];
        }
        return $rows;
    }

    /* Whose library holds the originals: the account that already has
       them; else the demo account that owned the first starter books; else
       a library account made for this (it is never signed in to). With
       [create] false, null if there is none. */
    private static function ownerId(bool $create = true): ?string
    {
        $holder = Audiobook::query()
            ->whereNull('source_audiobook_id')
            ->whereIn(DB::raw('LOWER(title)'), array_map('mb_strtolower', self::titles()))
            ->orderBy('created_at')
            ->value('caregiver_id');
        if ($holder !== null) {
            return $holder;
        }
        $demo = StarterLibrary::demoOwnerId();
        if ($demo !== null) {
            return $demo;
        }
        $library = Caregiver::where('email', 'library@paige.local')->value('caregiver_id');
        if ($library !== null || !$create) {
            return $library;
        }
        return Caregiver::create([
            'name'  => 'Paige Library',
            'email' => 'library@paige.local',
            'pin'   => (string) random_int(1000, 9999),
        ])->caregiver_id;
    }
}
