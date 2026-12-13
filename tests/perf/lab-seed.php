<?php

/**
 * LOCAL LAB DATA ONLY: fills a development database with about 90 published stories and 24 approved photos so the
 * front page, sections, author pages and search look like a real edition when measured (tests/perf/README.md).
 * Never run against production. The photos are generated (coloured shapes plus grain), not real pictures, and are
 * lighter than real news photos (1200 px JPEG about 70 KB here, about 210 KB for a sampled live lead).
 *
 * Usage, from the repository root on a local SQLite database:  php tests/perf/lab-seed.php
 */

use App\Enums\Role;
use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentCache;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (app()->environment('production') || config('database.default') !== 'sqlite') {
    fwrite(STDERR, "Refusing: lab data is for a local SQLite database only.\n");
    exit(1);
}
config(['media.allow_unscanned' => true]);
mt_srand(20261213);

$editor = User::firstOrCreate(['email' => 'lab-editor@example.invalid'], ['name' => 'Ada Okafor', 'password' => Str::random(40), 'role' => Role::Owner->value]);
$authors = [
    $editor,
    User::firstOrCreate(['email' => 'lab-reporter@example.invalid'], ['name' => 'Chinedu Eze', 'password' => Str::random(40), 'role' => Role::Author->value]),
    User::firstOrCreate(['email' => 'lab-desk@example.invalid'], ['name' => 'The Naija Mirror Newsroom', 'password' => Str::random(40), 'role' => Role::Author->value]),
];
foreach ($authors as $a) {
    if (! $a->slug) {
        $a->forceFill(['slug' => Str::slug($a->name)])->save();
    }
}

$cat = fn (string $slug, ?string $parent = null) => Category::firstOrCreate(['slug' => $slug], [
    'name' => Str::headline($slug), 'description' => 'Reporting on '.Str::headline($slug).'.',
    'parent_id' => $parent ? Category::where('slug', $parent)->value('id') : null,
]);
$cat('igbo');
$cat('south-east', 'igbo');
$cat('autonomist-movements');
$nigeriaTag = Tag::firstOrCreate(['slug' => 'nigeria'], ['name' => 'Nigeria']);
$seTag = Tag::firstOrCreate(['slug' => 'south-east'], ['name' => 'South-East']);

// 24 generated photos, 1600 x 1000, ingested and approved through the real pipeline (AVIF/WebP/JPEG derivatives).
$media = [];
$tmp = sys_get_temp_dir().'/nm-lab-'.getmypid();
@mkdir($tmp);
for ($i = 0; $i < 24; $i++) {
    $im = imagecreatetruecolor(1600, 1000);
    $base = [mt_rand(30, 200), mt_rand(30, 200), mt_rand(30, 200)];
    for ($y = 0; $y < 1000; $y += 4) {
        $c = imagecolorallocate($im, min(255, $base[0] + intdiv($y, 12)), min(255, $base[1] + intdiv($y, 20)), max(0, $base[2] - intdiv($y, 16)));
        imagefilledrectangle($im, 0, $y, 1599, $y + 3, $c);
    }
    for ($s = 0; $s < 40; $s++) {
        $c = imagecolorallocatealpha($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), mt_rand(30, 90));
        imagefilledellipse($im, mt_rand(0, 1600), mt_rand(0, 1000), mt_rand(60, 500), mt_rand(60, 500), $c);
    }
    for ($n = 0; $n < 90000; $n++) { // grain, so the JPEG weighs about what a photograph does
        $x = mt_rand(0, 1599);
        $y = mt_rand(0, 999);
        $rgb = imagecolorat($im, $x, $y);
        $d = mt_rand(-28, 28);
        imagesetpixel($im, $x, $y, imagecolorallocate($im, max(0, min(255, (($rgb >> 16) & 255) + $d)), max(0, min(255, (($rgb >> 8) & 255) + $d)), max(0, min(255, ($rgb & 255) + $d))));
    }
    $path = $tmp."/lab-$i.jpg";
    imagejpeg($im, $path, 88);
    $file = new UploadedFile($path, "lab-$i.jpg", 'image/jpeg', null, true);
    $m = app(MediaIngestor::class)->ingest($file, $editor, ['alt' => "Generated test picture $i", 'credit' => 'Lab fixture', 'license' => 'Test only']);
    $media[] = app(MediaPublisher::class)->approve($m->fresh(), $editor);
}

$plan = [
    // [category, count, tags, kind]
    ['nigeria', 14, [$nigeriaTag], 'news'],
    ['igbo', 8, [$seTag], 'news'],
    ['south-east', 4, [$seTag], 'news'],
    ['autonomist-movements', 14, [], 'news'],
    ['world', 10, [], 'news'],
    ['africa', 8, [], 'news'],
    ['business', 6, [$nigeriaTag], 'news'],
    ['sports', 6, [], 'news'],
    ['technology', 5, [], 'news'],
    ['health', 4, [$nigeriaTag], 'news'],
    ['culture', 4, [], 'news'],
    ['opinion', 6, [], 'opinion'],
];
$words = ['governor', 'assembly', 'court', 'budget', 'road', 'election', 'market', 'festival', 'diaspora', 'tribunal', 'ministry', 'university', 'flood', 'power', 'ports', 'naira', 'senate', 'council', 'youth', 'farmers'];
$n = 0;
foreach ($plan as [$slug, $count, $tags, $kind]) {
    $category = Category::where('slug', $slug)->first() ?? $cat($slug);
    for ($i = 1; $i <= $count; $i++, $n++) {
        $w = fn () => $words[mt_rand(0, count($words) - 1)];
        $title = $n === 0
            ? 'Imo State House of Assembly suspends sitting as lawmakers dispute the 2027 budget, road contracts and the payment of local government allowances'
            : Str::ucfirst($w()).' '.$w().' '.$w().' in '.Str::headline($slug).': what the '.$w().' means for the '.$w();
        $article = Article::create([
            'user_id' => $authors[$n % 3]->id,
            'category_id' => $category->id,
            'title' => Str::limit($title, 150, ''),
            'slug' => 'lab-'.$slug.'-'.$i,
            'excerpt' => 'A summary of the '.$w().' story: who decided, what changes for readers and what happens next, from the records and the people involved.',
            'body' => implode("\n\n", array_fill(0, 8, 'Reporting paragraph about the '.$w().' and the '.$w().', with attributed quotes and the public record it rests on. The story explains the decision, the people affected and the next steps.')),
            'status' => 'published',
            'kind' => $kind,
            'publish_at' => now()->subMinutes($n * 37),
            'first_published_at' => now()->subMinutes($n * 37),
            'content_updated_at' => now()->subMinutes($n * 37),
            'indexable' => true,
            'lead_media_id' => $n % 6 === 5 ? null : $media[$n % count($media)]->id, // one in six without a photo (section card)
            'featured' => $n === 0,
        ]);
        $article->tags()->sync(collect($tags)->pluck('id')->all());
    }
}
app(ContentCache::class)->bump();
echo "Lab data: $n stories, ".count($media)." photos.\n";
