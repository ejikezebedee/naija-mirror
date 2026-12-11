<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Models\Media;
use App\Models\NewsroomPackage;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\TextChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Text readers see beside the story that the desk writes outside the headline, summary and body: each source's title
 * and outlet (the "Sources and references" list, review R2-40) and the cover photo's caption and alt text (review
 * R2-37). SIMULATION: source pages are Http::fake answers and DNS a fake resolver; nothing here touches the internet.
 */
class ReaderLabelsTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private EditorialGates $gates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->gates = app(EditorialGates::class);
    }

    /** R2-40: a source's title must be the page's own words (its text, <title> or og:title), not the desk's. */
    public function test_simulated_g1_finds_each_source_title_on_its_page(): void
    {
        $page = '';
        $this->webWith(function () use (&$page) {
            return $page;
        });
        $p = $this->validPackage();
        $p['sources'][0]['title'] = 'Minister admits N50bn missing, says "we stole it"';

        $page = $this->sourcePage($p['sources'][0]['excerpt']);
        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertFalse($result->pass);
        $this->assertSame('title_not_found', $result->grounding['S1']);
        $this->assertStringContainsString('source S1: title_not_found', implode(' ', $result->reasons));

        // The page's headline, its <title> (with the site's name after it) or its og:title: case, punctuation and
        // entities do not matter, the words and their order do.
        $p['sources'][0]['title'] = 'Senate passes N54.99trn budget for 2025';
        foreach ([
            'headline' => '<html><body><h1>Senate passes N54.99trn budget &ndash; for 2025</h1><p>'.e($p['sources'][0]['excerpt']).'</p></body></html>',
            'title' => '<html><head><title>SENATE PASSES N54.99TRN BUDGET FOR 2025 - Premium Times Nigeria</title></head><body><p>'.e($p['sources'][0]['excerpt']).'</p></body></html>',
            'og:title' => '<html><head><meta property="og:title" content="Senate passes N54.99trn budget for 2025"></head><body><p>'.e($p['sources'][0]['excerpt']).'</p></body></html>',
        ] as $where => $html) {
            $page = $html;
            $this->assertSame('found', $this->gates->g1SourceAuthenticity($p)->grounding['S1'], $where);
        }
        // Another figure, or the words in another order, is not the page's title.
        foreach (['Senate passes N54.9trn budget for 2025', 'Budget for 2025 passes Senate'] as $title) {
            $p['sources'][0]['title'] = $title;
            $this->assertSame('title_not_found', $this->gates->g1SourceAuthenticity($p)->grounding['S1'], $title);
        }
        // Text only in a script or a meta description is not a name the page gives itself.
        $p['sources'][0]['title'] = 'Senate passes N54.99trn budget for 2025';
        $page = '<html><head><meta name="description" content="Senate passes N54.99trn budget for 2025"><script>var t = "Senate passes N54.99trn budget for 2025";</script></head><body><p>'
            .e($p['sources'][0]['excerpt']).'</p></body></html>';
        $this->assertSame('title_not_found', $this->gates->g1SourceAuthenticity($p)->grounding['S1']);
    }

    /** R2-40: a source's outlet must be named by the page (text, <title>, og:site_name) or by its address. */
    public function test_simulated_g1_finds_each_outlet_on_its_page_or_in_its_address(): void
    {
        $page = '';
        $this->webWith(function () use (&$page) {
            return $page;
        });
        $p = $this->validPackage();
        $excerpt = e($p['sources'][0]['excerpt']);
        $title = e($p['sources'][0]['title']);
        $page = '<html><body><h1>'.$title.'</h1><p>'.$excerpt.'</p></body></html>';

        $outlet = fn (string $name, string $url = 'https://www.premiumtimesng.com/business/cbn-raises-rate.html') => $this->gates->g1SourceAuthenticity(
            array_replace_recursive($p, ['sources' => [0 => ['outlet' => $name, 'url' => $url]]]))->grounding['S1'];

        // By the address: "Premium Times" for premiumtimesng.com, "The Punch" for punchng.com, "Arise News" for arise.tv.
        $this->assertSame('found', $outlet('Premium Times'));
        $this->assertSame('found', $outlet('The Punch', 'https://punchng.com/senate-budget'));
        $this->assertSame('found', $outlet('Arise News', 'https://www.arise.tv/senate-budget'));
        // A claim written as the outlet is refused, even when it starts with the outlet's name.
        $this->assertSame('outlet_not_found', $outlet('Punch: Police confirm 300 protesters dead', 'https://punchng.com/senate-budget'));
        $this->assertSame('outlet_not_found', $outlet('Arise: 300 shot dead', 'https://www.arise.tv/senate-budget'));
        $this->assertSame('outlet_not_found', $outlet('Vanguard'));
        // After the name in the address, only a fixed word that outlets add to their name: never a free word.
        foreach (['Arise Liar', 'Arise Riot Fake', 'Arise Massacre'] as $name) {
            $this->assertSame('outlet_not_found', $outlet($name, 'https://www.arise.tv/senate-budget'), $name);
        }
        $this->assertSame('outlet_not_found', $outlet('PunchNG Liars', 'https://punchng.com/senate-budget'));
        $this->assertSame('found', $outlet('Arise TV Nigeria', 'https://www.arise.tv/senate-budget'));
        $this->assertSame('found', $outlet('Punch Newspapers', 'https://punchng.com/senate-budget'));
        $this->assertSame('found', $outlet('The Guardian Nigeria', 'https://guardian.ng/senate-budget'));
        // By the page: its og:site_name or its text.
        $page = '<html><head><meta content="Vanguard News" property="og:site_name"></head><body><h1>'.$title.'</h1><p>'.$excerpt.'</p></body></html>';
        $this->assertSame('found', $outlet('Vanguard News'));
        $page = '<html><body><h1>'.$title.'</h1><p>'.$excerpt.'</p><footer>Copyright News Agency of Nigeria</footer></body></html>';
        $this->assertSame('found', $outlet('News Agency of Nigeria'));

        // At publication nothing is fetched: "found" recorded at submission now covers the title and outlet as well.
        $this->assertSame(['source S1: outlet_not_found at submission'],
            $this->gates->g1SourceAuthenticity($p, false, ['S1' => 'outlet_not_found', 'S2' => 'found'])->reasons);
    }

    /** R2-37, R2-40: the titles, outlets, caption and alt text are shown as plain text and checked as such (G7). */
    public function test_g7_refuses_markup_addresses_and_long_outlet_names_in_reader_labels(): void
    {
        $reasons = function (array $sources = [], ?array $cover = null): string {
            $p = array_replace_recursive($this->validPackage(), ['sources' => $sources]);
            if ($cover !== null) {
                $p['cover'] = $cover;
            }

            return implode(' | ', $this->gates->g7Metadata($p)->reasons);
        };
        $this->assertSame('', $reasons());
        $this->assertStringContainsString('the source S1 title is shown as plain text, but it contains HTML markup', $reasons([0 => ['title' => 'CBN <b>raises</b> rate']]));
        $this->assertStringContainsString('the source S2 outlet is shown as plain text, but it contains a web address', $reasons([1 => ['outlet' => 'NBS (see https://spam.example.net)']]));
        $this->assertStringContainsString('the source S2 outlet is shown as plain text, but it contains a web address', $reasons([1 => ['outlet' => 'www.spam.example.net']]));
        $this->assertStringContainsString('the outlet name has 11 words', $reasons([1 => ['outlet' => 'National Bureau of Statistics says inflation fell to its lowest level']]));
        $this->assertStringContainsString('the cover caption is shown as plain text, but it contains a Markdown link or image',
            $reasons([], ['alt' => 'The CBN building', 'caption' => 'File photo: [click](/x)']));
        $this->assertStringContainsString('the cover alt text is shown as plain text, but it contains HTML markup',
            $reasons([], ['alt' => 'The <img src=x> building', 'caption' => null]));
    }

    /**
     * R2-37: the cover's caption and alt text are recorded in the package when it arrives, so they are in the content
     * hash the verification is bound to; G4 and G5 read them like the story; and a caption changed after submission
     * stops the publication.
     */
    public function test_simulated_cover_caption_and_alt_are_hashed_checked_and_bound_to_the_verification(): void
    {
        $this->fakeWeb();
        $media = $this->deskMedia('File photo: the Central Bank of Nigeria headquarters in Abuja, 2019');

        $submitted = $this->api('POST', '/packages', $this->validPackage(['image_media_id' => $media->id]), $this->researchSecret)->assertCreated();
        $package = NewsroomPackage::query()->findOrFail($submitted->json('package.id'));
        $this->assertSame(['alt' => $media->alt, 'caption' => $media->caption], $package->payload['cover']);
        $this->assertSame(NewsroomPackage::hashPayload($package->payload), $package->content_hash);
        $withoutCover = $package->payload;
        unset($withoutCover['cover']);
        $this->assertNotSame(NewsroomPackage::hashPayload($withoutCover), $package->content_hash);

        // A "cover" sent by the caller is not the image's text: it is dropped and replaced.
        $sent = $this->validPackage(['image_media_id' => $media->id, 'headline' => 'Lagos State opens new ferry terminal to ease road traffic jams', 'sources' => $this->otherSources()]);
        $sent['cover'] = ['alt' => 'Something else entirely', 'caption' => null];
        $check = $this->api('POST', '/packages/check', $sent, $this->researchSecret)->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(NewsroomPackage::hashPayload($this->gates->withCover(array_diff_key($sent, ['cover' => true]) + ['quotes' => []])), $check->json('content_hash'));

        // The caption is read like the story: a figure that no excerpt has, a quotation that no source has.
        $check = fn (string $caption, string $alt = 'The Central Bank of Nigeria headquarters in Abuja') => $this->api('POST', '/packages/check',
            $this->validPackage(['image_media_id' => $this->deskMedia($caption, $alt)->id, 'headline' => 'Lagos State opens new ferry terminal to ease road traffic jams',
                'sources' => $this->otherSources(Str::random(4))]), $this->researchSecret)->assertOk()->json();
        $this->assertStringContainsString('G4: the cover caption states a figure or quantity not found in any source excerpt: "300"',
            implode(' | ', $check('Police said 300 protesters were shot outside the bank')['reasons']));
        $this->assertStringContainsString('G5: the cover caption quotes words that are not a declared quote or in a source excerpt',
            implode(' | ', $check('The governor said "we stole it" outside the bank')['reasons']));
        // A figure the sources give, the year the photo was taken, and an alt text that counts what it shows are fine.
        $this->assertTrue($check('File photo: the bank raised its rate to 27.5 per cent')['ok']);
        $this->assertTrue($check('File photo: the bank headquarters in Abuja, 2019', 'Two men walk past the bank headquarters in Abuja')['ok']);

        // Verified with the caption as submitted; the caption changes before publication: refused, nothing published.
        $this->api('POST', '/packages/'.$package->id.'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $package->content_hash],
            $this->verifySecret)->assertOk();
        $media->forceFill(['caption' => 'Police said 300 protesters were shot outside the bank'])->save();
        $this->api('POST', '/packages/'.$package->id.'/publish', [], $this->publishSecret)->assertStatus(422);
        $this->assertSame(NewsroomPackage::REFUSED, $package->fresh()->status);
        $this->assertStringContainsString('alt text or caption is not the one recorded when the package was submitted', (string) $package->fresh()->reason);
        $this->assertSame(0, Article::query()->count());
    }

    public function test_photo_years_are_left_out_of_the_caption_figure_check_but_counts_are_not(): void
    {
        foreach (['File photo, 2019' => null, 'File photo (2018).' => null, 'Taken in 2021 at the gate' => null, 'Lagos in 2020' => null,
            'File photo: President Tinubu in Abuja, May 2023' => null, 'Governor Sani (2018) at the rally' => null, 'Flooding in Kano during 2022, file photo' => null,
            '2000 protesters at the gate' => '2000', 'The 2023 inauguration' => '2023', 'File photo, 2019.5' => '2019.5',
            // A count in the year range is not a year because a preposition or punctuation follows it (R2-37 follow-up).
            '2000 in Kano were displaced by the floods' => '2000', 'Police killed 1999 in Lagos' => '1999', '2050 and more homes lost, Kano' => '2050',
            'Over 2000 in Kano were killed by soldiers, file photo' => '2000', 'Death toll rose to 1999, officials said' => '1999',
            'Police say the crowd reached 2000.' => '2000', 'Protesters, 2000 in all, at the toll gate' => '2000', 'Families displaced in 2000 homes' => '2000',
            'Abuja, 2019, killed in the clash' => '2019'] as $caption => $figure) {
            $this->assertSame($figure, TextChecks::unsupportedFigure(TextChecks::withoutPhotoYears($caption), []), $caption);
        }
    }

    /** SIMULATION: every source address answers this HTML (read when the request is made). */
    /**
     * Trial run 4: a date the story takes from the package's own dates (the event date, a source's publication date, both
     * checked by G2) is not an unsupported figure, though no excerpt states it. A plain number is still held to the
     * excerpts, and a date no package date or excerpt has is still refused.
     */
    public function test_g4_dates_from_the_packages_own_dates_are_not_unsupported_figures(): void
    {
        $p = $this->validPackage([
            'event_date' => '2026-12-10',
            'sources' => array_map(fn (array $s) => ['published_at' => '2026-12-11T09:15:00+01:00'] + $s, $this->validPackage()['sources']),
        ]);
        $p['body'] = self::BODY."\n\nThe committee met on 10 December 2026, and Premium Times reported the decision on 11 December.";
        $this->assertSame([], array_values(array_filter($this->gates->g4Traceability($p)->reasons, fn (string $r) => str_contains($r, 'figure or quantity'))));

        $plain = $p;
        $plain['body'] = self::BODY."\n\nThe committee has 11 members.";
        $this->assertStringContainsString('figure or quantity not found in any source excerpt: "11"', implode(' ', $this->gates->g4Traceability($plain)->reasons));

        $other = $p;
        $other['body'] = self::BODY."\n\nThe committee will meet again on 14 December.";
        $this->assertStringContainsString('figure or quantity not found in any source excerpt: "14"', implode(' ', $this->gates->g4Traceability($other)->reasons));
    }

    private function webWith(\Closure $html): void
    {
        Http::swap(new HttpFactory);
        Http::fake(['*' => fn () => Http::response($html(), 200, ['Content-Type' => 'text/html; charset=UTF-8'])]);
    }

    private function deskMedia(?string $caption, string $alt = 'The Central Bank of Nigeria headquarters in Abuja'): Media
    {
        return Media::query()->create([
            'uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => 'x.jpg', 'mime' => 'image/jpeg', 'size' => 1000,
            'width' => 800, 'height' => 600, 'sha256' => hash('sha256', Str::random()), 'alt' => $alt, 'caption' => $caption,
            'credit' => 'Photo: Someone, CC BY-SA 4.0, via Wikimedia Commons', 'license' => 'CC BY-SA 4.0', 'source_url' => 'https://commons.wikimedia.org/wiki/File:X.jpg',
            'scan_status' => 'clean', 'variants' => [], 'uploaded_by' => $this->desk->id,
        ]);
    }
}
