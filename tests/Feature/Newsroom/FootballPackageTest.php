<?php

namespace Tests\Feature\Newsroom;

use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Newsroom\AskFirst;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\TransferProof;
use App\Services\Newsroom\PackageRules;
use App\Support\TransferMirror;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Transfer Mirror in the newsroom's package: `format`, `transfer_status` and `deal`. SIMULATION: every page and every DNS
 * answer is made up (NewsroomApiHelpers), and so are the player and both clubs.
 */
class FootballPackageTest extends TestCase
{
    use NewsroomApiHelpers { validPackage as private bankPackage; }
    use RefreshDatabase;

    private const DEAL = ['player' => 'Dayo Testman', 'from' => 'Harbour Rovers', 'to' => 'Northgate Athletic', 'fee' => '€12 million', 'contract' => 'until June 2031', 'shirt_number' => 9, 'age' => 23];

    /** What a story says that tells of no finished transfer. */
    private const TRUE_OF_BOTH = [['id' => 'C1', 'text' => 'Dayo Testman wears the number 9 shirt.', 'consequential' => true, 'source_ids' => ['S1', 'S2', 'S3']]];

    /** Words that tell the end of no transfer. */
    private const RUMOUR = ['claims' => self::TRUE_OF_BOTH, 'headline' => 'Northgate Athletic are said to want striker Dayo Testman', 'summary' => 'The striker has been linked with the club, and both sides are said to have spoken about the number 9 shirt this week.'];

    /** The same story with what every story about a transfer carries. */
    private const REPORTED = ['format' => 'transfer-radar', 'transfer_status' => 'interest'] + self::RUMOUR;

    /** Football without a transfer. */
    private const PLAY = ['claims' => self::TRUE_OF_BOTH, 'headline' => 'Dayo Testman trains with the team before the cup final', 'summary' => 'The striker wore the number 9 shirt in training this week, and the coach was pleased with him.'];

    private Category $section;

    /** What the club's own page holds, when a test says so. */
    private ?string $clubHtml = null;

    private string $footballSecret = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->section = Category::query()->create(['slug' => 'transfer-mirror', 'name' => 'Transfer Mirror', 'description' => 'Football.', 'parent_id' => $this->category('sports')->id]);
        $this->fakeWeb(['https://northgateathletic.com/*' => fn () => Http::response($this->clubHtml ?? $this->sourcePage(...array_column($this->validPackage()['sources'], 'excerpt')), 200, ['Content-Type' => 'text/html; charset=UTF-8'])]);
        config(['football.clubs' => ['northgateathletic.com' => ['Northgate Athletic'], 'harbourrovers.com' => ['Harbour Rovers']] + (array) config('football.clubs'),
            'football.owners' => ['The Services' => ['premiumtimesng.com'], 'Punch Nigeria' => ['punchng.com']] + (array) config('football.owners')]);
    }

    /** A made-up football story that passes every gate; the helpers build their pages from it. */
    protected function validPackage(array $overrides = []): array
    {
        $p = $this->bankPackage();
        $p['sources'][0] = ['url' => 'https://www.premiumtimesng.com/sports/dayo-testman-northgate.html', 'title' => 'Northgate Athletic and the number 9 shirt',
            'excerpt' => 'Dayo Testman, 23, joined Northgate Athletic from Harbour Rovers for €12 million on Tuesday and signed until June 2031.'] + $p['sources'][0];
        $p['sources'][1] = ['url' => 'https://punchng.com/sports/testman-number', 'outlet' => 'Punch', 'type' => 'media', 'title' => 'Testman takes the number 9 shirt',
            'excerpt' => 'Northgate Athletic confirmed the striker will wear the number 9 shirt this season.'] + $p['sources'][1];
        $p['sources'][2] = ['id' => 'S3', 'url' => 'https://northgateathletic.com/news/dayo-testman', 'outlet' => 'Northgate Athletic', 'type' => 'official', 'title' => 'Testman takes the number 9 shirt',
            'excerpt' => 'Northgate Athletic have signed Dayo Testman from Harbour Rovers.', 'published_at' => $p['sources'][0]['published_at']];

        return array_replace($p, [
            'headline' => 'Northgate Athletic sign Dayo Testman from Harbour Rovers',
            'summary' => 'The striker will wear the number 9 shirt for the rest of the season, the club said in a statement on Tuesday.',
            'section' => 'transfer-mirror',
            'body' => <<<'TEXT'
Northgate Athletic have completed the signing of striker Dayo Testman, the club said in a statement after weeks of talks between the clubs.

The forward leaves Harbour Rovers after a long spell in which he became a trusted name in the side. Both clubs thanked each other for the way the talks were held, and neither side described the other terms of the move.

At his new club the striker takes the number 9 shirt, which had been free since the summer. The coach has asked for a player who can hold the ball with his back to goal and bring the wide players into the attack.

Supporters gathered outside the training ground when the news came. Some of them had followed the talks for weeks and said they hoped the new forward would settle quickly in the city and in the dressing room.

The Naija Mirror will follow his first matches for the club. His former team are expected to look for another forward before the window closes, and will speak about their plans when they are ready to do so.
TEXT,
            'claims' => [
                ['id' => 'C1', 'text' => 'Dayo Testman joined Northgate Athletic from Harbour Rovers.', 'consequential' => true, 'source_ids' => ['S1', 'S2', 'S3']],
                ['id' => 'C2', 'text' => 'He wears the number 9 shirt.', 'consequential' => false, 'source_ids' => ['S2']],
            ],
        ], $overrides);
    }

    private function sealed(array $more = []): array
    {
        return array_replace(['format' => 'deal-sealed', 'transfer_status' => 'deal-sealed', 'deal' => self::DEAL], $more);
    }

    private function publish(int $id): Article
    {
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk();

        return Article::query()->findOrFail(NewsroomPackage::query()->findOrFail($id)->article_id);
    }

    public function test_format_status_and_facts_reach_the_story_and_belong_to_what_is_approved(): void
    {
        $story = $this->publish($this->verifiedPackage($this->sealed()));
        $this->assertSame(['deal-sealed', 'deal-sealed', self::DEAL], [$story->football_format, $story->transfer_status, $story->deal()]);
        $this->assertSame($this->section->id, $story->category_id);

        $hash = $story->currentContentHash();
        $this->assertTrue($story->approvals()->where('content_hash', $hash)->where('decision', 'approved')->exists(), 'the approval is for the story with these fields');
        foreach (['football_format' => 'behind-the-deal', 'transfer_status' => 'medical', 'transfer_deal' => TransferMirror::encode(['fee' => '€15 million'] + self::DEAL)] as $field => $value) {
            $this->assertNotSame($hash, (clone $story)->fill([$field => $value])->currentContentHash(), $field.' cannot change unseen');
        }
    }

    public function test_a_package_without_the_new_fields_is_as_before(): void
    {
        $plain = PackageRules::validate($this->bankPackage());
        $this->assertSame([], array_intersect(['format', 'transfer_status', 'deal'], array_keys($plain)));
        $this->assertSame(NewsroomPackage::hashPayload($plain), NewsroomPackage::hashPayload(PackageRules::validate($this->bankPackage(['format' => null, 'transfer_status' => '', 'deal' => ['fee' => null]]))));

        // A story in the section that is about no transfer needs none of them, and a story without them keeps the content hash it always had.
        $story = $this->publish($this->verifiedPackage(self::PLAY));
        $this->assertSame([null, null, null], [$story->football_format, $story->transfer_status, $story->transfer_deal]);
        $before = array_diff_key($story->getAttributes(), array_flip(TransferMirror::FIELDS));
        $this->assertSame(Article::fieldsHash($before), Article::fieldsHash($story->getAttributes()));
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function wrongFields(): array
    {
        return [
            'a format elsewhere' => [['section' => 'business', 'format' => 'matchday'], 'format', 'only stories in the section "transfer-mirror" have a format'],
            'an unknown format' => [['format' => 'gossip'], 'format', 'the format is not known'],
            'a format that is no word' => [['format' => ['matchday']], 'format', 'must be a word from the list'],
            'a status alone' => [['transfer_status' => 'medical'], 'transfer_status', 'a transfer status needs a format'],
            'an unknown status' => [['format' => 'transfer-radar', 'transfer_status' => 'done'], 'transfer_status', 'the transfer status is not known'],
            'facts alone' => [['deal' => ['fee' => '€12 million']], 'deal', 'the facts of a deal need a format'],
            'an unknown fact' => [['format' => 'matchday', 'deal' => ['agent' => 'X']], 'deal', 'the fact "agent" is not known'],
            'a list of facts' => [['format' => 'matchday', 'deal' => 'all'], 'deal', 'must be an object'],
            'a number as a fee' => [['format' => 'matchday', 'deal' => ['fee' => 12]], 'deal', 'fee must be a text'],
            'a very long name' => [['format' => 'matchday', 'deal' => ['player' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']], 'deal', 'player must be a text of 1 to 120'],
            'a shirt number of 100' => [['format' => 'matchday', 'deal' => ['shirt_number' => 100]], 'deal', 'shirt_number must be a whole number'],
            'true as an age' => [['format' => 'matchday', 'deal' => ['age' => true]], 'deal', 'age must be a whole number'],
            'sealed before it is' => [['format' => 'deal-sealed', 'transfer_status' => 'medical'], 'format', 'only for a transfer that is officially confirmed'],
            'confirmed among reports' => [['format' => 'transfer-radar', 'transfer_status' => 'deal-sealed'], 'format', 'holds reports only'],
        ];
    }

    #[DataProvider('wrongFields')]
    public function test_wrong_fields_are_refused_in_plain_words(array $fields, string $field, string $reason): void
    {
        $answer = $this->api('POST', '/packages', $this->validPackage($fields), $this->researchSecret)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertStringContainsString($reason, implode(' ', (array) $answer->json('errors.'.$field)));
        $this->assertSame(0, NewsroomPackage::query()->count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function unprovenFacts(): array
    {
        return [
            'another player' => [['player' => 'Bayo Testman'], 'player: "Bayo Testman"'],
            'half a name joined to another' => [['to' => 'Harbour Athletic'], 'to: "Harbour Athletic"'],
            'a higher fee' => [['fee' => '€15 million'], 'fee: "€15 million"'],
            'another currency' => [['fee' => '£12 million'], 'fee: "£12 million"'],
            'another number' => [['shirt_number' => 10], 'shirt_number: "10"'],
            'another age' => [['age' => 24], 'age: "24"'],
            'a longer contract' => [['contract' => 'until June 2032'], 'contract: "until June 2032"'],
            'a medical nobody told' => [['medical' => 'passed on Monday'], 'medical: "passed on Monday"'],
        ];
    }

    #[DataProvider('unprovenFacts')]
    public function test_facts_that_stand_in_no_source_are_refused(array $fact, string $named): void
    {
        $answer = $this->api('POST', '/packages', $this->validPackage($this->sealed(['deal' => $fact + self::DEAL])), $this->researchSecret)->assertUnprocessable();
        $this->assertStringContainsString($named, implode(' ', $answer->json('package.gates.submission.gates.G4.reasons')));
    }

    public function test_a_claim_of_the_package_proves_no_fact(): void
    {
        $p = $this->validPackage($this->sealed(['deal' => ['nationality' => 'Ghanaian'] + self::DEAL]));
        $p['claims'][] = ['id' => 'C3', 'text' => 'Dayo Testman is Ghanaian.', 'consequential' => false, 'source_ids' => ['S1']];
        $answer = $this->api('POST', '/packages', $p, $this->researchSecret)->assertUnprocessable();
        $this->assertStringContainsString('nationality: "Ghanaian"', implode(' ', $answer->json('package.gates.submission.gates.G4.reasons')));
    }

    public function test_a_fact_goes_through_the_checks_of_every_other_text(): void
    {
        config(['autonomist_movements.movement_domains' => ['free-testland.org']]);
        $gates = app(EditorialGates::class);
        $with = fn (array $deal, array $more = []) => $this->validPackage($this->sealed(['deal' => $deal + self::DEAL]) + $more);
        $this->assertStringContainsString('names the address of a movement', implode(' ', $gates->g7Metadata($with(['contract' => 'see free-testland.org']))->reasons));
        $this->assertStringContainsString('loaded or celebratory words', implode(' ', $gates->g7Metadata($with(['medical' => 'our gallant freedom fighters'], ['movement' => true]))->reasons));
        $this->assertStringContainsString('fact of the deal "medical"', implode(' ', $gates->g5Rights($with(['medical' => 'he said "nobody ever told us that at all"']))->reasons));
        $long = 'one two three four five six seven eight nine ten eleven twelve thirteen';
        $p = $with(['contract' => $long]);
        $p['sources'][0]['excerpt'] = $long;
        $this->assertStringContainsString('copied from a source', implode(' ', $gates->g5Rights($p)->reasons));
    }

    public function test_an_address_that_is_marked_later_is_no_longer_shown_in_a_fact(): void
    {
        $story = $this->published($this->staff(), $this->section, ['football_format' => 'deal-sealed', 'transfer_status' => 'deal-sealed',
            'transfer_deal' => TransferMirror::encode(['player' => 'Dayo Testman', 'to' => 'free-testland.org eleven'])]);
        $pages = [$story->url(), '/football', '/football/deal-sealed'];
        $this->published($this->staff(), $this->section, ['title' => 'Something newer', 'football_format' => 'matchday']);
        $this->get($story->url())->assertOk()->assertSee('free-testland.org');
        config(['autonomist_movements.movement_domains' => ['free-testland.org']]);
        app(ContentCache::class)->bump();
        foreach ($pages as $address) {
            $this->get($address)->assertOk()->assertSee($story->title)->assertDontSee('free-testland');
        }
    }

    /** @return array<string, array{array<int, array<string, mixed>>, bool}> changes to the sources S1, S2, S3; whether the deal is proved */
    public static function confirmations(): array
    {
        $none = ['type' => 'media', 'url' => 'https://dailysportstest.com/a', 'outlet' => 'Daily Sports Test'];
        $says = fn (string $words) => ['excerpt' => $words];
        $one = $says('Northgate Athletic have confirmed the signing of Dayo Testman on Tuesday. He is 23, cost €12 million and signed until June 2031.');
        $two = $says('Dayo Testman has joined Northgate Athletic, the club announced in a statement. He takes the number 9 shirt.');

        return [
            'the club itself' => [[], true],
            'a league itself' => [[2 => ['url' => 'https://www.efl.com/news/1', 'outlet' => 'EFL', 'excerpt' => 'Dayo Testman has completed his move to Northgate Athletic.']], true],
            'a league that does not name the club' => [[2 => ['url' => 'https://www.efl.com/news/1', 'outlet' => 'EFL', 'excerpt' => 'Dayo Testman has completed his move to Southgate Town.']], false],
            'the club without any mark' => [[2 => ['type' => null]], true],
            'French that names no club' => [[2 => $says('Dayo Testman a signé un contrat avec le club, qui est heureux de cette arrivée.')], false],
            'French' => [[2 => $says('Northgate Athletic a recruté Dayo Testman en provenance de Harbour Rovers.')], true],
            'French: he will sign' => [[2 => $says('Dayo Testman devrait signer avec le club dans les prochains jours, selon une source.') + ['english' => false]], false],
            'French: he has not signed' => [[2 => $says('Dayo Testman n’a pas signé avec le club et reste à la disposition de la sélection.') + ['english' => false]], false],
            'German' => [[2 => $says('Northgate Athletic hat Dayo Testman von Harbour Rovers verpflichtet.')], true],
            'German that does not name the club' => [[2 => $says('Der Verein hat Dayo Testman verpflichtet, der Stürmer kommt von Harbour Rovers und ist da.')], false],
            'Spanish' => [[2 => $says('Northgate Athletic ha fichado a Dayo Testman.')], true],
            'Spanish that does not name the club' => [[2 => $says('El club ha fichado a Dayo Testman, que llega al equipo de la ciudad con el dorsal nueve.')], false],
            'Portuguese that names the club' => [[2 => $says('Northgate Athletic contratou Dayo Testman.')], true],
            'Portuguese' => [[2 => $says('O clube contratou Dayo Testman, que chega ao time e não esconde a alegria com a camisa.')], false],
            'Portuguese without a doubt' => [[2 => $says('O clube contratou Dayo Testman, que chega ao time com a camisa nove e uma grande alegria.')], false],
            'Italian' => [[2 => $says('Il Northgate Athletic ha acquistato Dayo Testman dal Harbour Rovers.')], true],
            'Italian that does not name the club' => [[2 => $says('Il club ha acquistato Dayo Testman, che arriva nella squadra della città con il numero nove.')], false],
            'Arabic' => [[2 => $says('أعلن النادي عن التعاقد مع Dayo Testman من فريق آخر في هذا اليوم على سبيل الانتقال')], false],
            'English that says it is not English' => [[2 => $says('Dayo Testman is expected to complete his signing for us this week.') + ['english' => false]], false],
            'a language without a list' => [[2 => $says('Dayo Testman, kulübümüzle sözleşme imzaladı ve bugün takıma katıldı.') + ['english' => false]], false],
            'the buying club about a player who leaves' => [[2 => $says('Dayo Testman has left the club, and we wish him well.')], false],
            'the buying club about a move to somebody else' => [[2 => $says('Dayo Testman has joined Southgate Town on loan.')], false],
            'the buying club sends him to the other club' => [[2 => $says('Dayo Testman has joined Harbour Rovers on loan.')], false],
            'the selling club says where he goes' => [[2 => ['url' => 'https://harbourrovers.com/a', 'outlet' => 'Harbour Rovers', 'excerpt' => 'Dayo Testman has left Harbour Rovers for Northgate Athletic.']], true],
            'the selling club in words we do not know' => [[2 => ['url' => 'https://harbourrovers.com/a', 'outlet' => 'Harbour Rovers', 'excerpt' => 'Dayo Testman has left the club and joins Northgate Athletic.']], false],
            'the selling club says only that somebody joins' => [[2 => ['url' => 'https://harbourrovers.com/a', 'outlet' => 'Harbour Rovers', 'excerpt' => 'Dayo Testman has joined on loan.']], false],
            'the selling club says only that he leaves' => [[2 => ['url' => 'https://harbourrovers.com/a', 'outlet' => 'Harbour Rovers', 'excerpt' => 'Dayo Testman has left the club.']], false],
            'the selling club gets him from the other club' => [[2 => ['url' => 'https://harbourrovers.com/a', 'outlet' => 'Harbour Rovers', 'excerpt' => 'Dayo Testman has joined from Northgate Athletic.']], false],
            'a league that turns the direction round' => [[2 => ['url' => 'https://www.efl.com/news/1', 'outlet' => 'EFL', 'excerpt' => 'Dayo Testman has completed his move from Northgate Athletic.']], false],
            'a league that names the club in another sentence' => [[2 => ['url' => 'https://www.efl.com/news/1', 'outlet' => 'EFL', 'excerpt' => 'Dayo Testman has completed his move. Northgate Athletic play on Saturday.']], false],
            'two outlets that do not say where he goes' => [[0 => $one, 1 => $says('Dayo Testman has joined, the club announced in a statement; he takes the number 9 shirt.'), 2 => $none], false],
            'hasn’t' => [[2 => $says('Dayo Testman hasn’t signed for the club.')], false],
            'hasn\'t' => [[2 => $says('Dayo Testman hasn\'t signed for the club.')], false],
            'isn’t' => [[2 => $says('The signing of Dayo Testman isn’t confirmed for the club.')], false],
            'can\'t' => [[2 => $says('The club can\'t welcome Dayo Testman.')], false],
            'French: without ne' => [[2 => $says('Dayo Testman a pas signé avec le club et il est dans une autre ville.')], false],
            'French: nobody' => [[2 => $says('Personne dans le club dit que Dayo Testman a signé avec les bleus.')], false],
            'German: not at all' => [[2 => $says('Der Verein hat Dayo Testman niemals verpflichtet und ist mit dem Kader zufrieden.')], false],
            'German: no' => [[2 => $says('Der Verein hat keinen Dayo Testman verpflichtet, das ist die Lage.')], false],
            'Spanish: neither' => [[2 => $says('El club tampoco ha fichado a Dayo Testman para el equipo de la ciudad.')], false],
            'Portuguese: without the accent' => [[2 => $says('O clube nao contratou Dayo Testman para o time da cidade com a camisa nove.')], false],
            'Italian: not even' => [[2 => $says('Il club ha nemmeno acquistato Dayo Testman per la squadra della città.')], false],
            'Arabic: did not' => [[2 => $says('النادي لم يعلن عن التعاقد مع Dayo Testman من فريق آخر في هذا اليوم')], false],
            'Arabic: and did not, with vowel signs' => [[2 => $says('النادي ولَمْ يعلن عن التعاقد مع Dayo Testman من فريق آخر في هذا اليوم')], false],
            'delighted to announce, without the name of the club' => [[2 => $says('We are delighted to announce the signing of Dayo Testman from Harbour Rovers.')], false],
            'his move to another club' => [[2 => $says('Dayo Testman has completed his move to Southgate Town.')], false],
            'the other club has signed him' => [[2 => $says('Harbour Rovers have signed Dayo Testman.')], false],
            'from another club than the one in the deal' => [[2 => $says('Northgate Athletic have signed Dayo Testman from Southgate Town.')], false],
            'a namesake' => [[2 => $says('Northgate Athletic have signed Bola Testman from Harbour Rovers.')], false],
            'a question' => [[2 => $says('Northgate Athletic have signed Dayo Testman?')], false],
            'somebody else is quoted' => [[2 => $says('“Northgate Athletic have signed Dayo Testman.”')], false],
            'a hope before it' => [[2 => $says('Fans say Northgate Athletic have signed Dayo Testman.')], false],
            'a condition after it' => [[2 => $says('Northgate Athletic have signed Dayo Testman from Harbour Rovers, subject to a medical.')], false],
            'two outlets, one in loose words' => [[0 => $says('Northgate Athletic confirmed on Tuesday that Dayo Testman, 23, signed for €12 million until June 2031.'), 1 => $two, 2 => $none], false],
            'two outlets that do not say who confirmed it' => [[0 => $says('Northgate Athletic have signed Dayo Testman. He is 23, cost €12 million and signed until June 2031.'), 1 => $says('Dayo Testman has joined Northgate Athletic. He takes the number 9 shirt.'), 2 => $none], false],
            'a new contract is no transfer' => [[2 => $says('Dayo Testman has signed a new contract with the club.')], false],
            'two outlets that both heard the club' => [[0 => $one, 1 => $two, 2 => $none], true],
            'two outlets, one of them unknown to the server' => [[0 => $one, 1 => ['url' => 'https://testblog.com/b', 'outlet' => 'Test Blog'] + $two, 2 => $none], false],
            'two outlets, both unknown to the server' => [[0 => ['url' => 'https://dailysportstest.com/b', 'outlet' => 'Daily Sports Test'] + $one, 1 => ['url' => 'https://testblog.com/b', 'outlet' => 'Test Blog'] + $two, 2 => $none], false],
            'a report and nobody official' => [[2 => $none], false],
            'one outlet that heard the club' => [[0 => $one, 2 => $none], false],
            'a blog that calls itself official' => [[2 => ['url' => 'https://testblog.com/a']], false],
            'an address like the name of the club, which anybody can buy' => [[2 => ['url' => 'https://northgate-athletic.com/a']], false],
            'a newspaper marked as official' => [[2 => ['url' => 'https://vanguardngr.com/a', 'outlet' => 'Vanguard']], false],
            'an official page of a club that is not in the deal' => [[2 => ['url' => 'https://www.avfc.co.uk/a']], false],
            'the club says it is not done yet' => [[2 => $says('Dayo Testman is expected to complete his signing for us this week.')], false],
            'a club that is not in the deal is no outlet either' => [[0 => $one, 1 => ['url' => 'https://www.avfc.co.uk/a', 'outlet' => 'Aston Villa'] + $two, 2 => $none], false],
            'the club speaks of somebody else' => [[2 => $says('We are delighted to announce the signing of Bayo Sample from Harbour Rovers.')], false],
            'the club denies it' => [[2 => $says('Northgate Athletic have not signed Dayo Testman.')], false],
            'two outlets of one owner' => [[0 => ['url' => 'https://www.mirror.co.uk/a', 'outlet' => 'Mirror'] + $one, 1 => ['url' => 'https://www.express.co.uk/a', 'outlet' => 'Express'] + $two, 2 => $none], false],
            'one report that repeats the other' => [[0 => $one, 1 => $says('Dayo Testman has joined Northgate Athletic, the club announced, according to Premium Times; he takes the number 9 shirt.'), 2 => $none], false],
            'the same text twice' => [[0 => $one, 1 => $says('Northgate Athletic have confirmed the signing of Dayo Testman from Harbour Rovers, 23; number 9 shirt.'), 2 => $none], false],
            'a person at the club, not the club' => [[0 => $one, 1 => $says('An insider confirmed that Dayo Testman has signed for Northgate Athletic; he takes the number 9 shirt.'), 2 => $none], false],
        ];
    }

    #[DataProvider('confirmations')]
    public function test_a_sealed_deal_needs_the_official_word(array $sources, bool $proved): void
    {
        foreach ([['format' => 'deal-sealed', 'transfer_status' => 'deal-sealed'], ['format' => 'breaking-news', 'transfer_status' => 'deal-sealed']] as $as) {
            $p = $this->validPackage($as + ['deal' => self::DEAL]);
            foreach ($sources as $n => $change) {
                $p['sources'][$n] = $change + $p['sources'][$n];
            }
            $reasons = implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
            $proved ? $this->assertSame('', $reasons) : $this->assertStringContainsString('does not show the official confirmation', $reasons);
        }
    }

    /** @return array<string, array{string, bool}> how a club may put it; made up, in the manner of real club pages; whether it goes out by itself */
    public static function wordings(): array
    {
        $rows = [
            ['Northgate Athletic have signed Dayo Testman from Harbour Rovers for £12 million.', true],
            ['Northgate Athletic have completed the signing of Dayo Testman from Harbour Rovers for an undisclosed fee.', true],
            ['Northgate Athletic FC has confirmed the signing of Dayo Testman on a four-year contract.', true],
            ['Dayo Testman has joined Northgate Athletic on loan until the end of the season.', true],
            ['Dayo Testman has completed his move to Northgate Athletic from Harbour Rovers.', true],
            ['Dayo Testman has completed her transfer from Harbour Rovers to Northgate Athletic.', true],
            ['Dayo Testman has signed for Northgate Athletic on a deal until June 2031.', true],
            ['Northgate Athletic have signed Dayo Testman on a permanent deal on 5 January.', true],
            ['Dayo Testman has left Harbour Rovers for Northgate Athletic.', true],
            ['Northgate Athletic have signed Dayo Testman on a free transfer!', true],
            ['We are delighted to announce the signing of Dayo Testman from Harbour Rovers.', false],
            ['The club is pleased to confirm that Dayo Testman has joined from Harbour Rovers.', false],
            ['Welcome to Northgate Athletic, Dayo Testman!', false],
            ['Nigeria striker Dayo Testman has joined Northgate Athletic.', false],
            ['Dayo Testman signs a four-year deal at Northgate Athletic.', false],
            ['Northgate Athletic can confirm that Dayo Testman has signed a contract until June 2031.', false],
            ['Dayo Testman is a Northgate Athletic player.', false],
            ['Northgate Athletic have agreed a fee with Harbour Rovers for Dayo Testman.', false],
            ['Dayo Testman has completed a medical ahead of his move to Northgate Athletic.', false],
            ['Northgate Athletic have signed Dayo Testman to a new contract.', false],
            ['Dayo Testman has joined Northgate Athletic on trial.', false],
            ['Northgate Athletic have signed Dayo Testman for 2027.', false],
            ['Northgate Athletic have signed Dayo Testman and Bola Sample.', false],
        ];

        return array_combine(array_column($rows, 0), $rows);
    }

    #[DataProvider('wordings')]
    public function test_which_sentences_of_a_club_are_plain_enough(string $words, bool $proved): void
    {
        $p = $this->validPackage($this->sealed());
        $p['sources'][2]['excerpt'] = $words;
        $this->assertSame($proved, app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->pass);
    }

    public function test_a_sealed_deal_needs_both_clubs_or_a_free_agent(): void
    {
        $why = fn (array $deal, string $words = 'Northgate Athletic have signed Dayo Testman.', string $headline = 'Northgate Athletic sign Dayo Testman') => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate(
            array_replace_recursive($this->validPackage(['deal' => null, 'headline' => $headline] + $this->sealed()), ['deal' => $deal, 'sources' => [2 => ['excerpt' => $words]]])))->reasons);
        $names = ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic'];
        $this->assertSame('', $why($names + ['from' => 'Harbour Rovers']));
        $this->assertSame('', $why($names + ['free_agent' => true]));
        $this->assertStringContainsString('in one of the fixed sentences', $why($names + ['free_agent' => true], headline: 'Northgate Athletic sign Dayo Testman from Harbour Rovers'), 'a free agent leaves no club');
        foreach ([$names, $names + ['free_agent' => false], ['player' => 'Dayo Testman', 'from' => 'Harbour Rovers'], ['to' => 'Northgate Athletic', 'from' => 'Harbour Rovers'], ['from' => 'Northgate Athletic FC'] + $names] as $deal) {
            $this->assertStringContainsString('"deal" must name the player, "to" and "from"', $why($deal));
        }
        $this->assertStringContainsString('does not show', $why($names + ['free_agent' => true], 'Northgate Athletic have signed Dayo Testman from Harbour Rovers.'));
        foreach (['yes', 1] as $odd) {
            $this->api('POST', '/packages', $this->validPackage($this->sealed(['deal' => $names + ['free_agent' => $odd]])), $this->researchSecret)->assertJsonValidationErrors('deal');
        }
        $this->api('POST', '/packages', $this->validPackage($this->sealed(['deal' => self::DEAL + ['free_agent' => true]])), $this->researchSecret)->assertJsonValidationErrors('deal');
        // It is a word to the gate, not a fact for readers.
        $this->assertSame(['player' => 'Dayo Testman'], TransferMirror::decode(TransferMirror::encode(['player' => 'Dayo Testman', 'free_agent' => true])));
        $this->assertTrue(app(EditorialGates::class)->g4Traceability($this->validPackage($this->sealed(['deal' => $names + ['free_agent' => true]])))->pass);
    }

    /** @return array<string, array{string, bool}> what the club's page holds; whether the sentence of the package stands there plainly */
    public static function pages(): array
    {
        $it = 'Northgate Athletic have signed Dayo Testman from Harbour Rovers';

        return [
            'as it is' => ['<p>The window is open. '.$it.'. More follows.</p>', true],
            'under a headline, broken over lines' => ["<p>\n  ".str_replace(' have ', "\n\n  <b>have</b> ", $it)."\n</p><p>More follows.</p>", true],
            'after a quotation that is closed' => ['<p>“We are glad,” the coach said. '.$it.'.</p>', true],
            'after a quoted block' => ['<blockquote><p>We are glad.</p></blockquote><p>'.$it.'.</p>', true],
            'a part of a longer sentence' => ['<p>Nobody at the club says that '.$it.'.</p>', false],
            'with words behind it' => ['<p>'.$it.', a hoax page wrote.</p>', false],
            'a question' => ['<p>'.$it.'?</p>', false],
            'a question in the headline too' => ['<h2>'.$it.'?</h2><p>'.$it.'.</p>', false],
            'in quotation marks' => ['<p>“'.$it.'.”</p>', false],
            'in straight marks' => ['<p>"'.$it.'"</p>', false],
            'in single marks' => ['<p>‘'.$it.'.’</p>', false],
            'cut off' => ['<p>'.$it.'...</p>', false],
            'inside a longer quotation' => ['<p>A hoax page wrote: “It is done. '.$it.'. He is here.” The club denied it.</p>', false],
            'inside a longer quotation in straight marks' => ['<p>A hoax page wrote: "It is done. '.$it.'. He is here."</p>', false],
            'inside a longer quotation in single marks' => ['<p>A hoax page wrote: ‘It is done. '.$it.'. He is here.’</p>', false],
            'inside a quotation of several paragraphs' => ['<p>A hoax page wrote: “It is done.</p><p>'.$it.'.</p><p>He is here.”</p>', false],
            'inside a quotation that opens every paragraph' => ['<p>A hoax page wrote: “It is done.</p><p>“It is official. '.$it.'.</p><p>“He is here.”</p>', false],
            'after a paragraph that introduces it' => ['<p>A hoax page wrote this:</p><p>'.$it.'.</p>', false],
            'after a headline that introduces it' => ['<h2>Rumours we do not believe:</h2><div><p>'.$it.'.</p></div>', false],
            'the second paragraph after an introduction' => ['<p>Our week:</p><p>We trained.</p><p>'.$it.'.</p>', true],
            'the first point of a list with an introduction' => ['<p>What fans made up:</p><ul><li>'.$it.'.</li></ul>', false],
            'a later point of a list with an introduction' => ['<p>What fans made up:</p><ul><li>The ground is sold.</li><li><p>So they say.</p><p>'.$it.'.</p></li></ul>', false],
            'a list inside a list with an introduction' => ['<p>What fans made up:</p><ol><li>Moves<ul><li>One.</li><li>'.$it.'.</li></ul></li></ol>', false],
            'after a list with an introduction' => ['<p>What fans made up:</p><ul><li>The ground is sold.</li></ul><p>'.$it.'.</p>', true],
            'a list without an introduction' => ['<p>Our news.</p><ul><li>'.$it.'.</li></ul>', true],
            'after a colon in the same block' => ['<p>Paper talk: the window is open. '.$it.'.</p>', false],
            'after a colon two sentences before' => ['<p>What we read today: nothing new. The window is open. '.$it.'.</p>', false],
            'after a time and a score in the same block' => ['<p>We play at 20:45. The last game ended 2:1. '.$it.'.</p>', true],
            'after a colon in another block' => ['<p>Paper talk: the window is open.</p><p>'.$it.'.</p>', true],
            'inside a quoted block' => ['<p>A hoax page wrote:</p><blockquote><p>It is done.</p><p>'.$it.'.</p></blockquote>', false],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_sentence_stands_plainly_on_the_page(string $html, bool $plain): void
    {
        $p = $this->validPackage($this->sealed());
        $this->clubHtml = '<title>Northgate Athletic</title><h1>'.$p['sources'][2]['title'].'</h1>'.$html;
        $g1 = fn (bool $yes) => app(EditorialGates::class)->g1SourceAuthenticity($p, ownerYes: $yes);
        $this->assertSame($plain, $g1(false)->pass, implode(' ', $g1(false)->reasons));
        $this->assertSame($plain ? 'found' : 'not_plain_on_page', $g1(false)->grounding['S3'] ?? null);
        // With the owner's yes the story does not rest on this sentence; every other rule about the page stays.
        $this->assertTrue($g1(true)->pass, implode(' ', $g1(true)->reasons));
        $recorded = array_replace(array_fill_keys(['S1', 'S2', 'S3'], 'found'), ['S3' => $g1(true)->grounding['S3']]);
        $this->assertSame([$plain, true], [app(EditorialGates::class)->g1SourceAuthenticity($p, false, $recorded)->pass, app(EditorialGates::class)->g1SourceAuthenticity($p, false, $recorded, true)->pass]);
    }

    public function test_a_no_after_the_yes_holds_back_a_sentence_that_was_not_plain_on_its_page(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $p = $this->validPackage($this->sealed());
        $this->clubHtml = '<title>Northgate Athletic</title><h1>'.$p['sources'][2]['title'].'</h1><p>'.rtrim($p['sources'][2]['excerpt'], '.').'?</p>';
        $this->api('POST', '/packages', $p, $this->researchSecret)->assertUnprocessable();
        $this->yes($p);
        $id = $this->verifiedPackage($p);
        $this->yes($p, 77, 'no');
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertUnprocessable();
        $this->assertSame(0, Article::query()->count());
    }

    public function test_the_gate_and_the_page_check_ask_for_the_same_sentence(): void
    {
        // An outlet's sentence that names nobody who confirmed it proves nothing, so its page is not asked for it.
        $p = $this->validPackage($this->sealed());
        $outlet = ['excerpt' => 'Northgate Athletic have signed Dayo Testman. Northgate Athletic have confirmed the signing of Dayo Testman.'] + $p['sources'][0];
        $this->assertTrue(TransferProof::standsPlainly($p, $outlet, 'Northgate Athletic have signed Dayo Testman? Northgate Athletic have confirmed the signing of Dayo Testman.'));
        $this->assertFalse(TransferProof::standsPlainly($p, $outlet, 'Northgate Athletic have signed Dayo Testman. Northgate Athletic have confirmed the signing of Dayo Testman?'));
        // The website of a club speaks for itself.
        $club = ['excerpt' => 'Northgate Athletic have signed Dayo Testman.'] + $p['sources'][2];
        $this->assertFalse(TransferProof::standsPlainly($p, $club, 'Northgate Athletic have signed Dayo Testman?'));
        $this->assertTrue(TransferProof::standsPlainly($this->validPackage(self::REPORTED), $club, 'Any page'), 'only a story about the end of a transfer is asked');
    }

    /** @return array<string, array{array<string, string>, bool}> */
    public static function dealNames(): array
    {
        $rows = [
            ['to', 'Northgate Athletic FC', true], ['to', 'Schalke 04', true], ['to', '1860 München', true], ['to', 'Paris Saint-Germain', true], ['player', "Dayo O'Testman", true], ['player', 'Jay-Jay Testman', true],
            ['to', 'a trial with Northgate Athletic', false], ['to', 'A Trial With Northgate', false], ['to', 'Northgate Athletic trial', false], ['to', 'Northgate Athletic Trial', false],
            ['to', 'Northgate Athletic, reports say', false], ['to', 'talks with Northgate Athletic', false], ['to', 'Northgate-on-Loan', false], ['to', 'Northgate & Southgate', false],
            ['player', 'Testman', false], ['player', 'nobody', false], ['player', 'Dayo Testman and Bola Sample', false], ['player', 'Not Dayo Testman', false], ['player', 'Testman 9', false], ['player', 'One Two Three Four Five Six', false],
            ['from', 'Harbour Rovers?', false], ['from', 'nowhere', false], ['from', 'Harbour Rovers On Loan', false],
        ];

        return array_combine(array_map(fn (array $row) => $row[0].' '.$row[1], $rows), $rows);
    }

    #[DataProvider('dealNames')]
    public function test_only_a_plain_name_fills_a_place_in_the_sentence(string $field, string $name, bool $plain): void
    {
        $deal = [$field => $name, ...array_diff_key(['player' => 'Dayo Testman', 'to' => 'Northgate Athletic', 'from' => 'Harbour Rovers'], [$field => 1])];
        $p = $this->validPackage(['deal' => null] + $this->sealed());
        $p['deal'] = $deal;
        config(['football.bodies' => ['northgateathletic.com' => 'A league'] + config('football.bodies'), 'football.clubs' => []]);
        $p['claims'][0]['text'] = $deal['player'].' has joined '.$deal['to'].'.';
        $p['headline'] = $deal['player'].' joins '.$deal['to'];
        $p['sources'][2]['excerpt'] = $deal['to'].' have signed '.$deal['player'].' from '.$deal['from'].'.';
        $why = implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        $plain ? $this->assertSame('', $why) : $this->assertStringContainsString('each a plain name', $why);
    }

    public function test_the_claim_itself_must_cite_the_official_word(): void
    {
        $p = $this->validPackage($this->sealed());
        $p['claims'][0]['source_ids'] = ['S1', 'S2'];
        $answer = $this->api('POST', '/packages', $p, $this->researchSecret)->assertUnprocessable();
        $this->assertStringContainsString('does not show the official confirmation', implode(' ', $answer->json('package.gates.submission.gates.G3.reasons')));
        $answer = $this->api('POST', '/packages', $this->validPackage($this->sealed(['deal' => ['fee' => '€12 million']])), $this->researchSecret)->assertUnprocessable();
        $this->assertStringContainsString('must name the player', implode(' ', $answer->json('package.gates.submission.gates.G3.reasons')));
    }

    public function test_the_official_word_is_asked_for_again_at_publication(): void
    {
        $id = $this->verifiedPackage($this->sealed());
        $package = NewsroomPackage::query()->findOrFail($id);
        $token = 999999;
        $this->assertTrue(app(EditorialGates::class)->publicationReport($package, $token)['gates']['G3']['pass']);
        $payload = $package->payload;
        $payload['sources'][2]['url'] = 'https://testblog.com/a';
        $package->forceFill(['payload' => $payload]);
        $report = app(EditorialGates::class)->publicationReport($package, $token);
        $this->assertStringContainsString('does not show the official confirmation', implode(' ', $report['gates']['G3']['reasons']));
    }

    public function test_a_collapsed_deal_needs_the_club_or_the_owners_yes(): void
    {
        $p = $this->collapsed();
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        $this->assertStringContainsString('told as collapsed', $why($p));
        $club = $p;
        foreach (['Talks with Harbour Rovers have ended and Dayo Testman will not join the club.', 'Dayo Testman won’t join the club.', 'Der Transfer von Dayo Testman ist geplatzt, sagt der Verein mit der Mannschaft.', 'The transfer of Dayo Testman to Northgate Athletic has not collapsed.',
            'The transfer of Dayo Testman to Southgate Town has collapsed.', 'Northgate Athletic have ended talks for Bola Sample.', 'The move of Dayo Testman has not collapsed, the club can say today.', 'The move of Dayo Testman hasn’t collapsed.', 'The move of Dayo Testman hasn\'t been called off.', 'The transfer of Dayo Testman didn’t fall through.', 'Talks about Dayo Testman have not ended.', 'Talks about Dayo Testman may not have ended.',
            'Le transfert de Dayo Testman n’est pas annulé, dit le club dans une note.', 'Der Transfer von Dayo Testman ist nicht geplatzt, sagt der Verein mit der Mannschaft.'] as $words) {
            $club['sources'][2]['excerpt'] = $words;
            $this->assertStringContainsString('told as collapsed', $why($club), $words);
        }
        foreach (['Dayo Testman will not join Northgate Athletic.', 'The transfer of Dayo Testman from Harbour Rovers to Northgate Athletic has collapsed.', 'Dayo Testman’s move to Northgate Athletic has been called off.', 'Northgate Athletic have ended talks with Harbour Rovers for Dayo Testman.'] as $words) {
            $club['sources'][2]['excerpt'] = $words;
            $this->assertSame('', $why($club), $words);
        }
    }

    /** What the office writes down when the owner presses Publish for this text. */
    private function yes(array $package, int $story = 77, string $what = 'send', ?string $engine = null): void
    {
        app(AuditLogger::class)->record('news_engine.wish', 'News engine', ['engine' => $engine, 'story' => $story, 'what' => $what] + ($what === 'send' ? ['seen' => TransferProof::seen($package)] : []));
    }

    /** Two engines: the live newsroom's (key research-pc) and the football engine (key football-pc). Whether each may use a yes for this text. */
    private function twoEngines(array $p): \Closure
    {
        [$football, $this->footballSecret] = NewsroomToken::issue('football-pc', ['stories:submit', 'media:submit', 'stories:read'], 90);
        config(['news_engine.token' => 'research-pc', 'news_engine.football.token_prefix' => 'football-pc']);
        $p = PackageRules::validate($p);

        return fn () => ['news' => TransferProof::ownerSaidYes($p, $this->researchToken->id, null), 'football' => TransferProof::ownerSaidYes($p, $football->id, null)];
    }

    public function test_a_yes_serves_only_the_engine_it_was_given_to(): void
    {
        $p = $this->collapsed();
        $may = $this->twoEngines($p);
        $this->assertSame(['news' => false, 'football' => false], $may());
        $this->yes($p, 12, engine: 'news');
        $this->assertSame(['news' => true, 'football' => false], $may(), 'a yes to the news engine');
        $this->yes($p, 12, 'no', 'news');
        $this->yes($p, 12, engine: 'football');
        $this->assertSame(['news' => false, 'football' => true], $may(), 'a yes to the football engine');
    }

    public function test_a_no_or_write_again_takes_back_only_the_yes_of_its_own_engine(): void
    {
        $p = $this->collapsed();
        $may = $this->twoEngines($p);
        foreach (['no', 'again'] as $what) {
            foreach (['news' => 'football', 'football' => 'news'] as $engine => $other) {
                $this->yes($p, 12, engine: 'news');
                $this->yes($p, 12, engine: 'football');
                $this->yes($p, 12, $what, $engine);
                $this->assertEquals([$engine => false, $other => true], $may(), $what.' on the page of '.$engine);
            }
        }
        // The other engine's newer yes for another text of event 12 is no word on this one either.
        $this->yes($p, 12, engine: 'football');
        $this->yes(['headline' => 'Quite another story'] + $p, 12, engine: 'news');
        $this->assertTrue($may()['football']);
    }

    public function test_a_wish_from_the_time_of_one_engine_belongs_to_the_live_newsroom(): void
    {
        $p = $this->collapsed();
        $may = $this->twoEngines($p);
        $this->yes($p, 12);
        $this->assertSame(['news' => true, 'football' => false], $may());
        $this->yes($p, 12, engine: 'football');
        $this->yes($p, 12, 'no');
        $this->assertSame(['news' => false, 'football' => true], $may());
        $this->yes($p, 12, engine: 'news');
        $this->yes($p, 12, 'no');
        $this->assertSame(['news' => false, 'football' => true], $may());
        // A name that is no engine of this site serves nobody.
        $this->yes($p, 12, 'no', 'football');
        foreach (['other', ''] as $strange) {
            $this->yes($p, 12, engine: $strange);
            $this->assertSame(['news' => false, 'football' => false], $may(), $strange);
        }
    }

    public function test_what_waits_for_the_owner_when_he_is_not_asked_before_every_story(): void
    {
        $this->twoEngines($this->validPackage());
        $football = NewsroomToken::query()->where('name', 'football-pc')->sole()->id;
        $why = fn (array $p, ?int $key = null) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p), $key ?? $football)->reasons);
        $story = fn (array $fields) => $this->validPackage($fields);
        // The live newsroom's key and a football story meet only while there is one newsroom: with two, every story of Transfer
        // Mirror counts as football's.
        $alone = function (array $p) use ($why): string {
            config(['news_engine.football.token_prefix' => '']);
            $says = $why($p, $this->researchToken->id);
            config(['news_engine.football.token_prefix' => 'football-pc']);

            return $says;
        };
        AskFirst::keep(false);
        // Football without a transfer and a proved end go out by themselves.
        $this->assertSame(['', ''], [$why($story(self::PLAY)), $why($story($this->sealed()))]);
        // A transfer that is not finished waits, also when its words are open, and so does one without a status.
        $open = $story(self::REPORTED);
        $this->assertSame('', $alone($open), 'the live newsroom is not touched');
        $this->assertStringStartsWith('owner_yes: ', $why($open, $this->researchToken->id), 'whoever handed it in');
        $this->assertStringStartsWith('owner_yes: ', $why($open));
        $this->assertStringContainsString('needs a "transfer_status"', $why($story(self::RUMOUR)));
        foreach ([$open, $story(self::RUMOUR)] as $p) {
            $this->assertStringEndsWith('; without that the owner must say yes to this text first', $why($p));
            $this->yes($p, 12, engine: 'news');
            $this->assertNotSame('', $why($p));
            $this->yes($p, 12, engine: 'football');
            $this->assertSame('', $why($p));
        }
        // Asked before every story, all of them wait.
        AskFirst::keep(true);
        foreach ([$story(self::PLAY), $story($this->sealed())] as $p) {
            $this->assertStringStartsWith('owner_yes: ', $why($p));
            $this->assertSame('', $alone($p));
            $this->assertStringStartsWith('owner_yes: ', $why($p, $this->researchToken->id));
            // His yes belongs to the football engine: it lifts nothing of a package that another key handed in.
            $this->yes($p, 12, engine: 'news');
            $this->yes($p, 12, engine: 'football');
            $this->assertSame('', $why($p));
            $this->assertStringStartsWith('owner_yes: ', $why($p, $this->researchToken->id));
        }
    }

    public function test_the_same_key_name_for_both_engines_gives_no_yes_to_either(): void
    {
        $p = $this->collapsed();
        $may = $this->twoEngines($p);
        $this->yes($p, 12, engine: 'news');
        $this->yes($p, 12, engine: 'football');
        config(['news_engine.football.token_prefix' => 'research-pc']);
        $this->assertSame(['news' => false, 'football' => false], $may());
        // One engine only, with its yes named or not: as it was.
        config(['news_engine.football' => ['url' => '', 'key' => '', 'token_prefix' => '']]);
        $this->assertSame(['news' => true, 'football' => false], $may());
    }

    public function test_the_way_from_the_button_to_the_site_keeps_the_two_engines_apart(): void
    {
        // Both engines have an event 12, and even the same text waits in both. The owner says yes on one page only.
        $p = $this->collapsed();
        $this->twoEngines($p);
        config(['news_engine.url' => 'http://news.test:8052', 'news_engine.key' => 'n', 'news_engine.football.url' => 'http://football.test:8053', 'news_engine.football.key' => 'f']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeWeb(['*/v1/story/12' => Http::response(['event' => 12, 'title' => 't', 'state' => 'done', 'why' => [], 'reports' => [], 'problems' => [], 'removed' => [], 'ask' => 'x', 'ask_text' => 'abc', 'ask_package' => $p]), '*/v1/wish' => Http::response(['ok' => true])]);
        $say = fn (string $page, array $form) => $this->signIn($this->staff(Role::Owner))->post('/admin/'.$page.'/stories/12', $form)->assertSessionHasNoErrors()->assertSessionHas('message');
        $yes = ['what' => 'send', 'text' => 'abc', 'seen' => TransferProof::seen($p)];
        // A yes on the News engine page opens nothing for football, and its key may not hand in a football story at all.
        $say('news-engine', $yes);
        $this->api('POST', '/packages', $p, $this->footballSecret)->assertUnprocessable()->assertJsonPath('waits_for', 'owner_yes');
        $this->api('POST', '/packages', $p, $this->researchSecret)->assertForbidden()->assertJsonPath('error.code', 'other_engine');
        $say('football-engine', $yes);
        $id = (int) $this->api('POST', '/packages', $p, $this->footballSecret)->assertCreated()->json('package.id');
        // A no on the other page changes nothing, a no on this page takes it back before it is published.
        $gate = fn () => app(EditorialGates::class)->publicationReport(NewsroomPackage::query()->findOrFail($id), 999999)['gates']['G3']['pass'];
        $say('news-engine', ['what' => 'no']);
        $this->assertTrue($gate());
        $say('football-engine', ['what' => 'no']);
        $this->assertFalse($gate());
    }

    private function collapsed(array $change = []): array
    {
        $p = $this->validPackage($change + ['headline' => 'Northgate Athletic end talks for Dayo Testman', 'summary' => 'The number 9 shirt has nobody to wear it for the rest of the season, the club said on Tuesday.', 'format' => 'breaking-news', 'transfer_status' => 'deal-collapsed', 'deal' => ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic', 'from' => 'Harbour Rovers']]);
        $p['claims'][0] = ['id' => 'C1', 'text' => 'The transfer of Dayo Testman to Northgate Athletic has collapsed.', 'consequential' => false, 'source_ids' => ['S1', 'S3']];

        return $p;
    }

    public function test_the_owners_yes_counts_for_the_text_he_saw_and_for_nothing_else(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $why = fn (array $p, ?NewsroomToken $token = null) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p), ($token ?? $this->researchToken)->id)->reasons);
        $p = $this->collapsed();
        $this->assertStringContainsString('told as collapsed', $why($p));
        $this->yes($p, what: 'again');
        app(AuditLogger::class)->record('news_engine.wish', 'News engine', ['story' => 77, 'what' => 'send']);
        $this->assertStringContainsString('told as collapsed', $why($p), 'a yes that does not say what was read is no yes');
        $this->yes($p);
        $this->assertSame('', $why($p));
        // The site adds the cover and the engine the picture; the words are the same.
        $this->assertSame('', $why(['headline' => ' '.$p['headline'].' '] + $p));
        // The address is a text that readers see too.
        $this->assertStringContainsString('told as collapsed', $why(['slug' => 'dayo-testman-has-signed'] + $p));
        $this->yes(['slug' => 'talks-for-testman'] + $p, 76);
        $this->assertSame('', $why(['slug' => ' talks-for-testman '] + $p));
        $this->assertStringContainsString('told as collapsed', $why(['slug' => 'dayo-testman-has-signed'] + $p));

        foreach (['headline' => 'Northgate Athletic call off the move for striker Dayo Testman', 'body' => $p['body'].' More.', 'format' => 'behind-the-deal', 'deal' => ['player' => 'Dayo Testman', 'to' => 'Harbour Rovers', 'from' => 'Northgate Athletic']] as $field => $other) {
            $this->assertStringContainsString('told as collapsed', $why([$field => $other] + $p), $field);
        }
        $this->assertNotSame('', $why(['transfer_status' => 'deal-sealed', 'sources' => array_slice($p['sources'], 0, 2)] + $p));

        // A yes to a new story is none for an update, and a yes to an update is for its story, its kind and its note.
        $change = ['story' => 5, 'revision' => 2, 'type' => 'update', 'note' => 'The club has spoken about the talks.'];
        $this->assertStringContainsString('told as collapsed', $why($p + ['change' => $change]));
        $this->yes($p + ['change' => $change], 79);
        $this->assertSame('', $why($p + ['change' => ['revision' => 3] + $change]));
        $this->assertSame('', $why($p + ['slug' => 'any-address', 'change' => $change]), 'a change leaves the address as it is');
        foreach (['story' => 6, 'type' => 'correction', 'note' => 'The club has said that the talks are over.'] as $field => $other) {
            $this->assertStringContainsString('told as collapsed', $why($p + ['change' => [$field => $other] + $change]), $field);
        }

        // Only the engine's own key, and nobody while the site has not been told which one that is.
        [$other] = NewsroomToken::issue('another-pc', ['stories:submit'], 90);
        $this->assertStringContainsString('told as collapsed', $why($p, $other));
        $this->assertStringContainsString('told as collapsed', implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons));
        config(['news_engine.token' => '']);
        $this->assertStringContainsString('told as collapsed', $why($p));
        config(['news_engine.token' => 'research-pc']);

        // The last word on the story counts, and a yes does not last.
        $this->yes($p, 78, 'no');
        $this->assertSame('', $why($p));
        $this->yes($p, 77, 'no');
        $this->assertStringContainsString('told as collapsed', $why($p));
        $this->yes($p);
        $this->travel(4)->days();
        $this->assertStringContainsString('told as collapsed', $why($p));
    }

    public function test_one_yes_puts_one_story_on_the_site_once(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $p = $this->collapsed();
        $this->api('POST', '/packages', $p, $this->researchSecret)->assertUnprocessable();
        $this->yes($p);
        $id = (int) $this->api('POST', '/packages', $p, $this->researchSecret)->assertCreated()->json('package.id');
        $package = NewsroomPackage::query()->findOrFail($id);
        $gate = fn () => app(EditorialGates::class)->publicationReport($package, 999999)['gates']['G3']['pass'];
        $this->assertTrue($gate());
        $twin = NewsroomPackage::query()->create(['newsroom_token_id' => $this->researchToken->id, 'status' => NewsroomPackage::PUBLISHED, 'content_hash' => str_repeat('a', 64), 'payload' => $package->payload]);
        $this->assertFalse($gate());
        $twin->forceFill(['status' => NewsroomPackage::REFUSED])->save();
        $this->assertTrue($gate());
    }

    public function test_a_package_from_before_the_yes_uses_it_up_when_it_is_published_after_it(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $p = PackageRules::validate($this->collapsed());
        $gate = fn () => TransferProof::ownerSaidYes($p, $this->researchToken->id, null);
        $twin = NewsroomPackage::query()->create(['newsroom_token_id' => $this->researchToken->id, 'status' => NewsroomPackage::HELD, 'content_hash' => str_repeat('a', 64), 'payload' => $p]);
        $this->travel(5)->minutes();
        $this->yes($p);
        $this->assertTrue($gate());
        $this->travel(5)->minutes();
        foreach ([NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW] as $status) {
            $twin->forceFill(['status' => $status, 'published_at' => now()])->save();
            $this->assertFalse($gate(), $status);
        }
        // One that went out before he was asked again has used nothing of the new yes.
        $this->travel(5)->minutes();
        $this->yes($p);
        $this->assertTrue($gate());
    }

    public function test_the_search_for_an_earlier_use_of_a_yes_stops_at_the_first(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $p = PackageRules::validate($this->collapsed());
        $this->yes($p);
        for ($n = 0; $n < 120; $n++) {
            NewsroomPackage::query()->create(['newsroom_token_id' => $this->researchToken->id, 'status' => NewsroomPackage::PUBLISHED, 'content_hash' => str_repeat('a', 64), 'payload' => $n === 0 ? $p : ['headline' => 'Another story '.$n]]);
        }
        $read = 0;
        NewsroomPackage::retrieved(function () use (&$read) {
            $read++;
        });
        $this->assertFalse(TransferProof::ownerSaidYes($p, $this->researchToken->id, null));
        $this->assertLessThan(120, $read);
    }

    public function test_a_true_deal_in_other_words_waits_for_the_owner(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p), $this->researchToken->id)->reasons);
        $p = $this->validPackage($this->sealed());
        $p['sources'][2]['excerpt'] = 'We are delighted to welcome Dayo Testman.';
        $this->assertStringContainsString('the owner must say yes', $why($p));
        $this->yes($p);
        $this->assertSame('', $why($p));
    }

    public function test_a_fact_is_plain_text(): void
    {
        $answer = $this->api('POST', '/packages', $this->validPackage($this->sealed(['deal' => ['player' => '<b>Dayo Testman</b>'] + self::DEAL])), $this->researchSecret)->assertUnprocessable();
        $this->assertStringContainsString('HTML', implode(' ', $answer->json('package.gates.submission.gates.G7.reasons')));
    }

    /** @return array<string, array{string, ?string}> a headline; what it tells ("completed", "collapsed" or nothing) */
    public static function headlines(): array
    {
        $rows = [
            ['Dayo Testman signs for Northgate Athletic', 'completed'], ['Dayo Testman signed by Northgate Athletic', 'completed'], ['Northgate Athletic sign Dayo Testman', 'completed'], ['Dayo Testman joins Northgate Athletic', 'completed'],
            ['Dayo Testman has joined Northgate Athletic', 'completed'], ['Dayo Testman completes his long awaited move to Northgate Athletic', 'completed'], ['Northgate Athletic: deal sealed for Dayo Testman', 'completed'],
            ['Northgate Athletic seal the transfer of Dayo Testman', 'completed'], ['Done deal: Dayo Testman and Northgate Athletic', 'completed'], ['Dayo Testman leaves Harbour Rovers for Northgate Athletic', 'completed'],
            ['Dayo Testman will join Northgate Athletic', 'completed'], ['Dayo Testman to join Northgate Athletic', 'completed'], ['Northgate Athletic confirm the signing of Dayo Testman', 'completed'],
            ['Dayo Testman signe à Northgate Athletic', 'completed'], ['Northgate Athletic verpflichtet Dayo Testman', 'completed'], ['Northgate Athletic ficha a Dayo Testman', 'completed'], ['Northgate Athletic contrata Dayo Testman', 'completed'], ['Northgate Athletic ingaggia Dayo Testman', 'completed'],
            ['Dayo Testman move to Northgate Athletic falls through', 'collapsed'], ['Dayo Testman transfer to Northgate Athletic collapses', 'collapsed'], ['Dayo Testman talks with Northgate Athletic have collapsed', 'collapsed'], ['Dayo Testman move to Northgate Athletic called off', 'collapsed'],
            ['Northgate Athletic end talks for Dayo Testman', 'collapsed'], ['Dayo Testman will not join Northgate Athletic', 'collapsed'], ['Dayo Testman: transfert à Northgate Athletic échoué', 'collapsed'], ['Dayo Testman und Northgate Athletic: Wechsel geplatzt', 'collapsed'],
            ['Dayo Testman y Northgate Athletic: fracasa el fichaje', 'collapsed'], ['Dayo Testman e Northgate Athletic: acordo fracassou', 'collapsed'], ['Dayo Testman e Northgate Athletic: accordo saltato', 'collapsed'],
            ['Northgate Athletic want to sign Dayo Testman', null], ['Northgate Athletic could sign Dayo Testman', null], ['Dayo Testman is close to joining Northgate Athletic', null], ['Dayo Testman set to join Northgate Athletic', null],
            ['Dayo Testman has a medical at Northgate Athletic', null], ['Dayo Testman move to Northgate Athletic could collapse', null], ['Northgate Athletic and Dayo Testman agree terms', null],
            // Only an uncertain word directly before a verb excuses it, and only this verb.
            ['Northgate Athletic win race to sign Dayo Testman', 'completed'], ['Northgate Athletic win the battle to sign Dayo Testman', 'completed'], ['Deal done to sign Dayo Testman', 'completed'],
            ['Northgate Athletic: agreed deal to sign Dayo Testman completed', 'completed'], ['Northgate Athletic take their chance to sign Dayo Testman', 'completed'], ['Northgate Athletic can confirm the signing of Dayo Testman', 'completed'],
            ['Northgate Athletic in May signed Dayo Testman', 'completed'], ['Northgate Athletic could sign Bola Sample and sign Dayo Testman', 'completed'], ['Northgate Athletic want to sign Bola Sample as Dayo Testman joins', 'completed'],
            ['Dayo Testman could join Southgate Town as his move to Northgate Athletic collapses', 'collapsed'], ['Northgate Athletic in talks to sign Dayo Testman', null], ['Northgate Athletic in bid to sign Dayo Testman', null], ['Dayo Testman might be unveiled by Northgate Athletic', null],
        ];

        return array_combine(array_column($rows, 0), $rows);
    }

    #[DataProvider('headlines')]
    public function test_the_words_count_whatever_the_fields_say(string $headline, ?string $told): void
    {
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        $calm = ['headline' => 'Northgate Athletic want Dayo Testman'] + self::RUMOUR;
        foreach ([['headline' => $headline] + $calm, ['summary' => $headline.', people in the city say today, and more is expected to follow.'] + $calm] as $text) {
            foreach ([['format' => 'transfer-radar', 'transfer_status' => 'interest', 'deal' => ['player' => 'Dayo Testman']], ['format' => 'breaking-news', 'transfer_status' => 'report'], ['format' => 'breaking-news'], []] as $fields) {
                $p = $this->validPackage($text + $fields);
                $p['sources'] = array_slice($p['sources'], 0, 2);
                $p['claims'][0]['source_ids'] = ['S1', 'S2'];
                match (true) {
                    ! isset($fields['transfer_status']) => $this->assertStringContainsString('needs a "transfer_status"', $why($p)),
                    $told === null => $this->assertSame('', $why($p)),
                    default => $this->assertStringContainsString('told as '.$told.', but its status is "'.$fields['transfer_status'].'"', $why($p)),
                };
            }
        }
        // Outside Transfer Mirror these words are free.
        $this->assertSame('', $why(['section' => 'business'] + $this->validPackage(['headline' => $headline])));
    }

    public function test_words_with_their_proof_go_out_and_both_ends_need_both_proofs(): void
    {
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        $told = ['format' => 'breaking-news', 'transfer_status' => 'deal-sealed', 'deal' => self::DEAL];
        $this->assertSame('', $why($this->validPackage($told)), 'the club says it in one plain sentence');
        $both = $why($this->validPackage(['headline' => 'Dayo Testman joins Northgate Athletic', 'summary' => 'Dayo Testman will not join Northgate Athletic. The striker wore the number 9 shirt for the rest of the season.'] + $told));
        $this->assertStringContainsString('told as collapsed, but the package does not show the official confirmation', $both);
        $this->assertStringNotContainsString('told as completed', $both);
        foreach (['Dayo Testman joins Northgate Athletic after another move falls through', 'Dayo Testman and Northgate Athletic: the move falls through'] as $headline) {
            $this->assertStringContainsString('told as completed and collapsed', $why($this->validPackage(['headline' => $headline] + $this->sealed())));
        }
    }

    /** @return array<string, array{string, string, ?bool}> a headline; the end it tells; whether it goes out with the proof in place */
    public static function forms(): array
    {
        $rows = [];
        foreach (['Dayo Testman joins Northgate Athletic', 'Dayo Testman joins Northgate Athletic from Harbour Rovers', 'Dayo Testman signs for Northgate Athletic', 'Dayo Testman signs for Northgate Athletic from Harbour Rovers',
            'Northgate Athletic sign Dayo Testman', 'Northgate Athletic signs Dayo Testman from Harbour Rovers', 'Northgate Athletic confirm the signing of Dayo Testman', 'Northgate Athletic FC confirms the signing of Dayo Testman',
            'Deal sealed: Dayo Testman joins Northgate Athletic from Harbour Rovers', 'Deal sealed: Northgate Athletic sign Dayo Testman', 'Dayo Testman has joined Northgate Athletic on loan', 'Northgate Athletic have signed Dayo Testman from Harbour Rovers for €12 million',
        ] as $headline) {
            $rows[] = [$headline, 'deal-sealed', true];
        }
        foreach (['Northgate Athletic win race to sign Dayo Testman', 'Deal done to sign Dayo Testman for Northgate Athletic', 'Northgate Athletic: agreed deal to sign Dayo Testman completed', 'Northgate Athletic can confirm the signing of Dayo Testman',
            'Dayo Testman and Bola Sample join Northgate Athletic', 'Northgate Athletic sign Dayo Testman and Bola Sample', 'Northgate Athletic sign Bola Sample', 'Northgate Athletic sign Bola Sample from Dayo Testman',
            'Dayo Testman joins Northgate Athletic from Southgate Town', 'Dayo Testman joins Southgate Town', 'Dayo Testman joins Northgate Athletic after Southgate Town pull out', 'Dayo Testman signs for Harbour Rovers from Northgate Athletic',
            'Northgate Athletic sign striker Dayo Testman', 'Northgate Athletic sign Testman', 'Paper talk: Dayo Testman joins Northgate Athletic', 'Dayo Testman joins Northgate Athletic, reports say', 'Dayo Testman joins Northgate Athletic?', '‘Dayo Testman joins Northgate Athletic’',
            'Dayo Testman joins Northgate Athletic ❌', 'Dayo Testman joins Northgate Athletic. Bola Sample signs too', 'Deal sealed', 'DEAL SEALED! Dayo Testman joins Northgate Athletic', 'Northgate Athletic have their man Dayo Testman',
        ] as $headline) {
            $rows[] = [$headline, 'deal-sealed', false];
        }
        foreach (['Dayo Testman will not join Northgate Athletic', 'Dayo Testman’s move to Northgate Athletic falls through', 'Dayo Testman transfer to Northgate Athletic from Harbour Rovers collapses', 'Northgate Athletic end talks for Dayo Testman', 'Deal collapsed: Dayo Testman will not join Northgate Athletic',
            'The transfer of Dayo Testman to Northgate Athletic has collapsed'] as $headline) {
            $rows[] = [$headline, 'deal-collapsed', true];
        }
        foreach (['Dayo Testman’s move to Southgate Town falls through', 'Bola Sample will not join Northgate Athletic', 'Northgate Athletic end talks for Dayo Testman and Bola Sample', 'Dayo Testman stays with Harbour Rovers'] as $headline) {
            $rows[] = [$headline, 'deal-collapsed', false];
        }

        return array_combine(array_map(fn (array $row) => $row[0].' ('.$row[1].')', $rows), $rows);
    }

    /** The proof is in place in all of these: what is asked here is whether the words say no more than the proof. */
    #[DataProvider('forms')]
    public function test_only_a_sentence_in_a_fixed_form_goes_out_by_itself(string $headline, string $status, bool $passes): void
    {
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        $p = $this->validPackage($this->sealed(['headline' => $headline, 'format' => 'breaking-news', 'transfer_status' => $status]));
        if ($status === 'deal-collapsed') {
            $p['sources'][2]['excerpt'] = 'Dayo Testman will not join Northgate Athletic.';
        }
        $passes ? $this->assertSame('', $why($p)) : $this->assertStringContainsString('in one of the fixed sentences', $why($p));

        // In the summary the same sentence counts the same, whatever the headline says and whatever else is in the summary.
        $true = $status === 'deal-sealed' ? 'Dayo Testman joins Northgate Athletic' : 'Dayo Testman will not join Northgate Athletic';
        $p['headline'] = $true;
        $p['summary'] = rtrim($headline, '.').'. The number 9 shirt is ready for the rest of the season, the club said on Tuesday.';
        $passes ? $this->assertSame('', $why($p)) : $this->assertStringContainsString('in one of the fixed sentences', $why($p));
    }

    public function test_names_in_another_sentence_prove_nothing_for_this_one(): void
    {
        $why = fn (string $headline, string $summary, array $more = []) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($this->validPackage($more + $this->sealed(['headline' => $headline, 'summary' => $summary]))))->reasons);
        $more = 'The striker takes the number 9 shirt for the rest of the season.';
        $this->assertSame('', $why('Harbour Rovers lose before the cup final', 'Dayo Testman has joined Northgate Athletic from Harbour Rovers. '.$more));
        $this->assertStringContainsString('“Northgate Athletic have their new striker”', $why('Northgate Athletic have their new striker', 'Dayo Testman has joined Northgate Athletic from Harbour Rovers. '.$more));
        foreach (['Dayo Testman has joined Northgate Athletic. '.$more, 'Dayo Testman and Northgate Athletic are in the news. '.$more] as $summary) {
            $this->assertStringContainsString('“Northgate Athletic sign Bola Sample”', $why('Northgate Athletic sign Bola Sample', $summary));
            $this->assertStringContainsString('“Northgate Athletic sign Bola Sample”', $why('Northgate Athletic sign Bola Sample', $summary, ['format' => 'breaking-news']));
        }
    }

    /** @return array<string, array{string}> a sentence about a move that never goes out by itself without its proof */
    public static function waiting(): array
    {
        $rows = [];
        foreach (['Northgate Athletic buy Dayo Testman for €12 million', 'Northgate Athletic secure Dayo Testman on a four-year deal', 'Northgate Athletic snap up Dayo Testman', 'Dayo Testman pens four-year contract at Northgate Athletic',
            'Official: Dayo Testman to Northgate Athletic', 'Dayo Testman moves to Northgate Athletic', 'Dayo Testman loaned to Northgate Athletic', 'Dayo Testman move to Northgate Athletic is off', 'Talks over Dayo Testman have ended',
            'Dayo Testman rejects Northgate Athletic', 'Dayo Testman is not joining Northgate Athletic', 'Dayo Testman fails medical at Northgate Athletic', 'Northgate Athletic have their man Dayo Testman', 'Dayo Testman stays with Harbour Rovers',
            'Northgate Athletic land Dayo Testman', 'Dayo Testman swaps Harbour Rovers for Northgate Athletic', 'Northgate Athletic welcome Dayo Testman', 'Dayo Testman is a Northgate Athletic player', 'Dayo Testman arrives at Northgate Athletic',
            'Here we go: Dayo Testman and Northgate Athletic', 'Northgate Athletic parade Dayo Testman', 'Northgate Athletic beat Southgate Town to Dayo Testman', 'Northgate Athletic wrap up Dayo Testman business', 'Dayo Testman passes medical at Northgate Athletic',
            'Northgate Athletic get Dayo Testman', 'Dayo Testman, the new face of Northgate Athletic', 'Northgate Athletic walk away from Dayo Testman', 'Dayo Testman snubs Northgate Athletic', 'Northgate Athletic decide against Dayo Testman', 'The Dayo Testman saga is over',
            'Northgate Athletic snare Dayo Testman and could play him on Saturday', 'Northgate Athletic want the cup and present Dayo Testman', 'Northgate Athletic end interest in Dayo Testman', 'Northgate Athletic win race to sign Dayo Testman', 'Dayo Testman denies Northgate Athletic', 'Efforts to sign Dayo Testman pay off for Northgate Athletic', 'Dayo Testman held up the Northgate Athletic shirt',
            // An ordinary word of football beside it says nothing about what happened.
            'Northgate Athletic add Dayo Testman to squad', 'Dayo Testman off to Northgate Athletic after cup final', 'Dayo Testman reunites with coach at Northgate Athletic', 'Northgate Athletic reveal Dayo Testman before match', 'Dayo Testman says goodbye to Harbour Rovers fans',
            'Northgate Athletic, close to the title, get Dayo Testman', 'Northgate Athletic win Dayo Testman race', 'Dayo Testman picks Northgate Athletic over champions Southgate Town', 'Northgate Athletic bring in Dayo Testman ahead of derby', 'Northgate Athletic lose out on Dayo Testman',
            'Northgate Athletic strengthen squad with Dayo Testman', 'Harbour Rovers cash in on Dayo Testman after league win', 'Dayo Testman to wear number 9 for champions Northgate Athletic',
            'Winner Dayo Testman heads for Northgate Athletic', 'Northgate Athletic win battle for Dayo Testman', 'Harbour Rovers lose Dayo Testman to Northgate Athletic', 'Injured Dayo Testman heads to Northgate Athletic', 'Top scorer Dayo Testman now at Northgate Athletic', 'Banned striker Dayo Testman finds new home at Northgate Athletic',
            // A football word before a name is no part of it, a place is no club after "bring in", and a club may be called Stars.
            'Champions Northgate Athletic bring in Dayo Testman', 'Captain Dayo Testman is Northgate Athletic’s first summer addition', 'Teenager Bola Sample chooses Northgate Athletic', 'Young Dayo Testman gone to Northgate Athletic',
            'Champions Northgate Athletic bring in Testman', 'Coach pleased with Remo Stars and Dayo Testman', 'Shooting Stars present captain Dayo Testman', 'Teenager Bola Sample chooses Remo Stars'] as $words) {
            $rows[$words] = [$words];
        }

        return $rows;
    }

    /** The rule is turned round: what is not known to be unfinished, reported, proved or about something else waits. */
    #[DataProvider('waiting')]
    public function test_a_wording_that_nobody_knows_waits(string $words): void
    {
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        $deal = ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic', 'from' => 'Harbour Rovers'];
        foreach ([null, 'breaking-news', 'african-spotlight'] as $format) {
            $this->assertStringContainsString('needs a "transfer_status"', $why($this->validPackage(['headline' => $words, 'format' => $format] + self::PLAY)), 'without a status');
            $this->assertStringContainsString('needs a "transfer_status"', $why($this->validPackage(['summary' => $words.'. The coach was pleased with the training this week.', 'format' => $format] + self::PLAY)), 'without a status, in the summary');
        }
        foreach (['report', 'interest', 'negotiations', 'agreement', 'medical'] as $status) {
            $as = ['format' => 'transfer-radar', 'transfer_status' => $status, 'deal' => $deal];
            $this->assertStringContainsString('the owner must say yes to this text first', $why($this->validPackage(['headline' => $words] + $as + self::RUMOUR)), $status);
            $this->assertStringContainsString('the owner must say yes to this text first', $why($this->validPackage(['summary' => $words.'. The coach was pleased with the training this week.'] + $as + self::RUMOUR)), $status.', in the summary');
        }
        // With the proof of one deal in place, this sentence is still not the one that was proved.
        $this->assertStringContainsString('in one of the fixed sentences', $why($this->validPackage($this->sealed(['headline' => 'Dayo Testman joins Northgate Athletic', 'summary' => $words.'. The number 9 shirt is ready for the season.']))));
    }

    /** @return array<string, array{string, string}> */
    public static function unfinished(): array
    {
        $rows = [];
        foreach (['report' => ['Dayo Testman is linked with Northgate Athletic', 'Northgate Athletic reportedly eye Dayo Testman', 'Dayo Testman moves to Northgate Athletic, reports say', 'Northgate Athletic get Dayo Testman, according to reports', 'Dayo Testman is rumoured to like Northgate Athletic', 'Northgate Athletic want Dayo Testman: he scored twice on Saturday'],
            'interest' => ['Northgate Athletic want Dayo Testman', 'Dayo Testman wanted by Northgate Athletic and Southgate Town', 'Northgate Athletic could sign Dayo Testman', 'Northgate Athletic are interested in Dayo Testman', 'Northgate Athletic monitor Dayo Testman', 'Northgate Athletic plan bid for Dayo Testman',
                'Dayo Testman might leave Harbour Rovers', 'Northgate Athletic consider a loan for Dayo Testman', 'Dayo Testman scores twice as Northgate Athletic consider a bid', 'Northgate Athletic would like Dayo Testman, who scored the winning goal',
                'Dayo Testman not for sale', 'No deal yet for Dayo Testman', 'Dayo Testman future in doubt', 'Harbour Rovers listen to offers for Dayo Testman', 'Dayo Testman talks at an early stage', 'Northgate Athletic deny reports about Dayo Testman', 'Northgate Athletic have asked about Dayo Testman',
                'Northgate Athletic lead race to sign Dayo Testman', 'Southgate Town join race for Dayo Testman'],
            'negotiations' => ['Northgate Athletic in talks over Dayo Testman', 'Northgate Athletic and Harbour Rovers in talks for Dayo Testman', 'Northgate Athletic open talks for Dayo Testman', 'Talks over Dayo Testman continue', 'Harbour Rovers reject bid for Dayo Testman', 'Northgate Athletic in talks to buy Dayo Testman',
                'Northgate Athletic make offer for Dayo Testman', 'Northgate Athletic are negotiating with Dayo Testman'],
            'agreement' => ['Northgate Athletic and Dayo Testman agree terms', 'Northgate Athletic agree fee for Dayo Testman', 'Northgate Athletic reach agreement for Dayo Testman', 'Dayo Testman is close to Northgate Athletic move'],
            'medical' => ['Dayo Testman has a medical at Northgate Athletic', 'Dayo Testman set for Northgate Athletic medical', 'Dayo Testman due for medical at Northgate Athletic', 'Dayo Testman expected at Northgate Athletic for medical']] as $status => $sentences) {
            foreach ($sentences as $words) {
                $rows[$words] = [$words, $status];
            }
        }

        return $rows;
    }

    #[DataProvider('unfinished')]
    public function test_words_that_show_a_move_is_not_finished_go_out(string $words, string $status): void
    {
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        $as = ['format' => 'transfer-radar', 'transfer_status' => $status, 'deal' => ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic', 'from' => 'Harbour Rovers']];
        $this->assertSame('', $why($this->validPackage(['headline' => $words] + $as + self::RUMOUR)));
        $this->assertSame('', $why($this->validPackage(['summary' => $words.'. The striker scored in the last match of the league.'] + $as + self::RUMOUR)));
        // It is about a transfer, so it never goes out without a word that says how far it is.
        $this->assertStringContainsString('needs a "transfer_status"', $why($this->validPackage(['headline' => $words] + self::PLAY)));
    }

    /** The news engine copies the rule from this page, so the page and the code say the same, letter for letter. */
    public function test_the_word_lists_stand_in_the_document_as_they_are_in_the_code(): void
    {
        $page = str_replace("\r\n", "\n", (string) file_get_contents(base_path('docs/newsroom/ARCHITECTURE.md')));
        foreach (['TELLS_COLLAPSED', 'TELLS_COMPLETED', 'UNCERTAIN', 'TRANSFER', 'PLAY', 'FOOTBALL', 'AFTER', 'FIRST', 'BESIDE', 'OPEN', 'CLAUSE', 'HIM', 'NOBODY'] as $list) {
            $words = (new \ReflectionClassConstant(TransferProof::class, $list))->getValue();
            $this->assertTrue(str_contains($page, "\n    ".$list."\n    ".$words."\n"), $list.' differs');
        }
    }

    /** @return array<string, array{string, string}> football without a transfer */
    public static function play(): array
    {
        $rows = [];
        foreach (['matchday' => ['Northgate Athletic beat Harbour Rovers 2-1', 'Dayo Testman scores twice in Northgate Athletic win', 'Harbour Rovers hold Northgate Athletic to a goalless draw', 'Northgate Athletic secure a late win at Harbour Rovers', 'Northgate Athletic lose at home for the first time this season',
            'Northgate Athletic beat Harbour Rovers to reach the cup final', 'Late penalty gives Harbour Rovers a point', 'Northgate Athletic move up to second in the league', 'Rain stops the match between Northgate Athletic and Harbour Rovers', 'Harbour Rovers lose at home to Northgate Athletic', 'Northgate Athletic win battle for the title', 'Injured Dayo Testman misses the final against Harbour Rovers', 'Northgate Athletic held by Harbour Rovers', 'Dayo Testman and Bola Sample nominated for top prize', 'Femi Example named head coach of Testland', 'Harbour Rovers part company with coach Femi Example'],
            'football-history' => ['The night Harbour Rovers won their first cup', 'How Harbour Rovers became champions without losing a match', 'Remembering the goal that made Dayo Testman famous', 'The captain who played a final with a broken hand'],
            'wonderkids' => ['Bola Sample, 16, is the youngest scorer in the league', 'The teenager who makes Harbour Rovers dream', 'Young striker Bola Sample scores on his debut', 'Five young players to watch this season'],
            'african-spotlight' => ['Dayo Testman is named African player of the year award winner', 'Nigeria qualify for the Africa Cup of Nations', 'Testland name squad for the qualifiers', 'Dayo Testman captains Nigeria for the first time'],
            'breaking-news' => ['Dayo Testman out for six weeks with knee injury', 'Harbour Rovers sack coach after five defeats', 'Referee suspended after cup final', 'Dayo Testman banned for three matches', 'Harbour Rovers lose appeal against points deduction', 'League orders replay after crowd trouble'],
            'player-comparison' => ['Dayo Testman and Bola Sample compared: goals, passes and minutes', 'Who has scored more goals, Testman or Sample?'],
            'daily-roundup' => ['Football roundup: three wins, two red cards and a record']] as $format => $headlines) {
            foreach ($headlines as $words) {
                $rows[$words] = [$words, $format];
            }
        }

        return $rows;
    }

    #[DataProvider('play')]
    public function test_football_without_a_transfer_needs_no_status_and_no_yes(string $words, string $format): void
    {
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p))->reasons);
        foreach ([['format' => $format], [], ['format' => $format, 'deal' => ['player' => 'Dayo Testman', 'age' => 23, 'nationality' => 'Nigerian', 'shirt_number' => 9]]] as $fields) {
            $this->assertSame('', $why($this->validPackage(['headline' => $words] + $fields + self::PLAY)));
            $this->assertSame('', $why($this->validPackage(['summary' => $words.'. The coach was pleased with the team.'] + $fields + self::PLAY)));
        }
    }

    public function test_what_makes_a_story_one_about_a_transfer_and_the_way_out_of_it(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p), $this->researchToken->id)->reasons);
        $needs = fn (array $p) => $this->assertStringContainsString('needs a "transfer_status"', $why($p));
        $this->assertSame('', $why($this->validPackage(self::PLAY)));
        foreach (['transfer-radar', 'deal-sealed', 'behind-the-deal'] as $format) {
            $needs($this->validPackage(['format' => $format] + self::PLAY));
        }
        foreach (['to' => 'Northgate Athletic', 'from' => 'Harbour Rovers', 'fee' => '€12 million', 'contract' => 'until June 2031', 'medical' => 'on Tuesday'] as $fact => $value) {
            $needs($this->validPackage(['format' => 'matchday', 'deal' => [$fact => $value]] + self::PLAY));
        }
        // Words nobody knows, and an outlet that tells the end of a transfer in its headline, whatever ours says.
        $needs($this->validPackage(['headline' => 'Big day for Dayo Testman'] + self::PLAY));
        $needs($this->validPackage(['summary' => 'It has happened, people in the city say. Everybody is talking about it.'] + self::PLAY));
        $p = $this->validPackage(self::PLAY);
        $p['claims'][0]['source_ids'] = ['S1', 'S2'];
        $p['sources'][1]['title'] = 'Dayo Testman signs for Northgate Athletic';
        $needs($p);
        // The answer says what to do: every status by its name, and the owner's yes.
        $odd = $this->validPackage(['headline' => 'Big day for Dayo Testman'] + self::PLAY);
        foreach (['report, interest, negotiations, agreement, medical, deal-sealed, deal-collapsed', 'the owner must say yes to this text first'] as $words) {
            $this->assertStringContainsString($words, $why($odd));
        }
        $this->yes($odd);
        $this->assertSame('', $why($odd));
        $this->assertSame('', $why(['section' => 'sports', 'headline' => 'Northgate Athletic buy Dayo Testman'] + $this->validPackage()), 'general sport has its own checks');
    }

    public function test_the_proof_of_one_deal_carries_no_second_one(): void
    {
        $why = fn (string $summary, array $more = []) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($this->validPackage($more + $this->sealed(['headline' => 'Dayo Testman joins Northgate Athletic', 'summary' => $summary]))))->reasons);
        foreach (['Northgate Athletic also land Bola Sample.', 'Bola Sample is there for the new season too.', 'The club has a second new striker for the season.', 'Bola Sample follows him.', 'Southgate Town lost Bola Sample on the same day.'] as $second) {
            $this->assertStringContainsString('in one of the fixed sentences', $why($second), $second);
        }
        foreach (['The striker takes the number 9 shirt for the rest of the season.', 'He has a contract until June 2031.', 'The fee is €12 million.', 'Dayo Testman scored in the Africa Cup of Nations for the Super Eagles.', 'Fans of Northgate Athletic celebrated outside the stadium.'] as $fine) {
            $this->assertSame('', $why($fine), $fine);
        }
    }

    public function test_the_note_of_a_change_and_the_facts_beside_the_story_tell_no_end_either(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p), $this->researchToken->id)->reasons);
        $change = fn (string $note) => ['change' => ['story' => 5, 'revision' => 2, 'type' => 'update', 'note' => $note]];
        $facts = fn (array $deal) => ['deal' => $deal + ['player' => 'Dayo Testman']];
        foreach ([$change('Dayo Testman has now signed.'), $facts(['contract' => 'signed until 2031']), $facts(['medical' => 'failed medical']), $facts(['fee' => 'deal sealed at €12 million'])] as $n => $told) {
            $p = $this->validPackage($told + self::REPORTED);
            $this->assertStringContainsString('but its status is "interest"', $why($p), 'row '.$n);
            $this->yes($p, 80 + $n);
            $this->assertSame('', $why($p), 'the owner reads the note and the facts');
        }
        $this->assertStringContainsString('needs a "transfer_status"', $why($this->validPackage($change('Dayo Testman has now signed.') + self::PLAY)));
        $this->assertSame('', $why($this->validPackage($change('The coach has spoken about the striker.') + $facts(['contract' => 'until June 2031', 'medical' => 'on Tuesday']) + self::REPORTED)));
        // Beside a proved deal they may say the same, and not another one.
        $this->assertSame('', $why($this->validPackage($change('Dayo Testman has now signed.') + $this->sealed())));
        $this->assertStringContainsString('in one of the fixed sentences', $why($this->validPackage($change('Bola Sample has now signed too.') + $this->sealed())));
        $this->assertStringContainsString('told as completed and collapsed', $why($this->validPackage($change('The move has fallen through.') + $this->sealed())));
    }

    /** The net that does not depend on the headline: what the package itself says in its claims. */
    public function test_a_claim_that_tells_the_end_of_this_transfer_waits_whatever_the_headline_says(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $why = fn (array $p) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($p), $this->researchToken->id)->reasons);
        $claims = fn (string $text, ?string $by = null) => ['claims' => [...self::TRUE_OF_BOTH, ['id' => 'C2', 'text' => $text, 'consequential' => false, 'source_ids' => ['S1']] + ($by === null ? [] : ['attributed_to' => $by])]];
        $both = ['headline' => 'Dayo Testman scores twice in Northgate Athletic win'];
        foreach (['Dayo Testman joined Northgate Athletic on Tuesday.', 'Northgate Athletic have signed Testman.', 'Dayo Testman’s move to Northgate Athletic has collapsed.'] as $told) {
            $p = $this->validPackage($claims($told) + $both + self::PLAY);
            $this->assertStringContainsString('claim C2 tells the end of one', $why($p));
            $this->yes($p, 70);
            $this->assertSame('', $why($p));
            $deal = ['deal' => ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic']];
            $this->assertStringContainsString('claim C2 tells its end', $why($this->validPackage($claims($told) + $deal + self::REPORTED)));
            // A claim that names who said it is not the desk's own voice; where such claims are allowed is asked elsewhere.
            $this->assertStringNotContainsString('claim C2 tells', $why($this->validPackage($claims($told, 'A Test Newspaper') + $both + self::PLAY)));
            $this->assertStringNotContainsString('claim C2 tells', $why($this->validPackage($claims($told, 'A Test Newspaper') + $deal + self::REPORTED)));
        }
        $this->assertSame('', $why($this->validPackage($this->sealed())));
        // An older transfer beside a match: it names only one of those the headline is about.
        foreach (['Dayo Testman, who signed from Southgate Town last year, scored the third goal.', 'Bola Sample joined Harbour Rovers in January.'] as $old) {
            $this->assertSame('', $why($this->validPackage($claims($old) + $both + self::PLAY)), $old);
        }
    }

    public function test_a_sentence_of_the_note_about_the_player_shows_that_the_move_is_not_finished(): void
    {
        $why = fn (string $note, array $more = self::REPORTED) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($this->validPackage(
            ['change' => ['story' => 5, 'revision' => 2, 'type' => 'update', 'note' => $note], 'deal' => ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic']] + $more)))->reasons);
        foreach (['Dayo Testman is now a Northgate Athletic player.', 'The coach has spoken. Testman is at Northgate Athletic.', 'Northgate Athletic and Harbour Rovers shook hands.'] as $note) {
            $this->assertStringContainsString('this one does not: “', $why($note), $note);
        }
        foreach (['The coach has spoken about the striker.', 'Northgate Athletic want Dayo Testman this week.', 'An earlier version was wrong about the date.', 'Dayo Testman scored on Saturday.'] as $note) {
            $this->assertSame('', $why($note), $note);
        }
    }

    public function test_every_part_of_a_sentence_about_the_player_is_open(): void
    {
        $why = fn (string $headline) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($this->validPackage(['headline' => $headline, 'deal' => ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic']] + self::REPORTED)))->reasons);
        foreach (['Northgate Athletic wanted Dayo Testman; he is now theirs', 'Northgate Athletic wanted Dayo Testman: the striker is theirs', 'Northgate Athletic wanted him and she is theirs',
            'Northgate Athletic wanted more goals; the club has its answer', 'Northgate Athletic could be happy because the winger is theirs'] as $headline) {
            $this->assertStringContainsString('this one does not: “', $why($headline), $headline);
        }
        // "He" adds a part that is asked and takes none away, with a player in the facts and without one.
        $as = fn (string $headline, array $deal) => implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($this->validPackage(['headline' => $headline, 'deal' => $deal] + self::REPORTED)))->reasons);
        foreach ([['player' => 'Dayo Testman', 'to' => 'Northgate Athletic'], ['to' => 'Northgate Athletic'], []] as $deal) {
            foreach (['The paperwork is finished and he could play on Sunday', 'He could play on Sunday because the paperwork is finished', 'The shirt is his; the striker could play on Sunday'] as $headline) {
                $this->assertStringContainsString('this one does not: “', $as($headline, $deal), $headline.' '.json_encode($deal));
                $this->assertStringContainsString('this one does not: “', implode(' ', app(EditorialGates::class)->g3Corroboration(PackageRules::validate($this->validPackage(['summary' => $headline.'. Northgate Athletic want him this week.', 'deal' => $deal] + self::REPORTED)))->reasons), $headline.', in the summary');
            }
            $this->assertSame('', $as('Northgate Athletic want the striker and he could cost €12 million', $deal));
        }
        foreach (['Northgate Athletic want Dayo Testman; he could cost €12 million', 'Northgate Athletic want the striker', 'Northgate Athletic are interested; talks could begin this week'] as $headline) {
            $this->assertSame('', $why($headline), $headline);
        }
    }

    public function test_the_words_with_the_picture_tell_no_end_that_the_story_does_not_prove(): void
    {
        config(['news_engine.token' => 'research-pc']);
        $why = fn (array $p, array $cover) => implode(' ', app(EditorialGates::class)->g3Corroboration(['cover' => $cover + ['alt' => 'Dayo Testman in training', 'caption' => null]] + PackageRules::validate($p), $this->researchToken->id)->reasons);
        $report = $this->validPackage(self::REPORTED);
        $this->assertSame('', $why($report, []));
        foreach ([['caption' => 'Dayo Testman signs for Northgate Athletic.'], ['alt' => 'Dayo Testman joins Northgate Athletic']] as $cover) {
            $this->assertStringContainsString('of the picture tells the end of a transfer', $why($report, $cover));
            // The owner is told that his yes does not cover the picture, so it does not.
            $this->yes($report);
            $this->assertStringContainsString('of the picture tells the end of a transfer', $why($report, $cover));
            $this->assertSame('', $why($this->validPackage($this->sealed()), $cover));
        }
        $this->assertStringContainsString('of the picture', $why($this->validPackage($this->sealed()), ['caption' => 'Bola Sample signs for Northgate Athletic.']));
        $this->assertStringContainsString('of the picture', $why($this->validPackage(self::PLAY), ['caption' => 'Dayo Testman signs for Northgate Athletic.']));
        // Another picture for a story on the site goes through the same question.
        $later = fn (array $p) => implode(' ', app(EditorialGates::class)->coverReport(['cover' => ['alt' => 'x', 'caption' => 'Dayo Testman signs for Northgate Athletic.']] + $p)['gates']['G7']['reasons']);
        $this->assertStringContainsString('of the picture tells the end of a transfer', $later($report));
        $this->assertStringNotContainsString('of the picture tells', $later($this->validPackage($this->sealed())));
    }

    public function test_a_change_says_again_what_a_football_story_is(): void
    {
        $sealed = $this->publish($this->verifiedPackage($this->sealed()));
        $before = (int) $sealed->fresh()->revision;
        $change = fn (Article $story, string $note, array $more = []) => ['change' => ['story' => $story->id, 'revision' => (int) $story->fresh()->revision, 'type' => 'correction', 'note' => $note]] + $more;
        $off = ['headline' => 'Dayo Testman move from Harbour Rovers to Northgate Athletic falls through', 'summary' => 'The striker stays where he is after all, and the club will look for somebody else for the number 9 shirt this week.'];

        $answer = $this->api('POST', '/packages', $this->validPackage($change($sealed, 'The move has fallen through.', $off)), $this->researchSecret)->assertUnprocessable();
        $this->assertStringContainsString('format: ', implode(' ', $answer->json('package.gates.submission.gates.change.reasons')));
        // Without the words too: the old "Deal sealed" would stay on a text that does not say it.
        $answer = $this->api('POST', '/packages', $this->validPackage($change($sealed, 'The club has spoken again.', self::PLAY)), $this->researchSecret)->assertUnprocessable();
        $this->assertStringContainsString('format: ', implode(' ', $answer->json('package.gates.submission.gates.change.reasons')));
        $this->assertSame(['deal-sealed', 'deal-sealed', $before], [$sealed->fresh()->football_format, $sealed->fresh()->transfer_status, (int) $sealed->fresh()->revision]);
        // With a format it says everything anew, and a status that is left out is gone.
        $this->publish($this->verifiedPackage($change($sealed, 'An earlier version was wrong about the club.', ['format' => 'breaking-news'] + self::PLAY)));
        $this->assertSame(['breaking-news', null, null], [$sealed->fresh()->football_format, $sealed->fresh()->transfer_status, $sealed->fresh()->transfer_deal]);
    }

    public function test_a_report_can_become_a_sealed_deal(): void
    {
        $said = ['format' => 'transfer-radar', 'transfer_status' => 'medical', 'deal' => ['player' => 'Dayo Testman']];
        $story = $this->publish($this->verifiedPackage($said + self::RUMOUR));
        $change = fn (string $note) => ['change' => ['story' => $story->id, 'revision' => (int) $story->fresh()->revision, 'type' => 'update', 'note' => $note]];

        $body = $this->validPackage()['body'];
        $this->publish($this->verifiedPackage($change('The coach has spoken about the striker.') + $said + self::RUMOUR + ['body' => $body."\n\nThe coach spoke about the striker after training and said he was pleased with him."]));
        $this->assertSame(['transfer-radar', 'medical', ['player' => 'Dayo Testman']], [$story->fresh()->football_format, $story->fresh()->transfer_status, $story->fresh()->deal()]);

        // The same words with another status are a change too.
        $text = ['body' => $story->fresh()->body];
        $this->publish($this->verifiedPackage($change('The club has now confirmed the move.') + $text + $this->sealed()));
        $this->assertSame(['deal-sealed', 'deal-sealed', self::DEAL], [$story->fresh()->football_format, $story->fresh()->transfer_status, $story->fresh()->deal()]);
    }

    public function test_the_site_is_the_second_guard_whoever_writes(): void
    {
        $workflow = app(ArticleWorkflow::class);
        $editor = $this->staff();
        $input = ['category_id' => $this->section->id, 'title' => 'A move', 'excerpt' => 'x', 'body' => 'x', 'kind' => 'news', 'status' => 'draft', 'football_format' => 'deal-sealed', 'transfer_status' => 'medical'];
        foreach ([$input, ['category_id' => $this->category('business')->id, 'football_format' => 'matchday', 'transfer_status' => null] + $input, ['football_format' => null] + $input,
            ['transfer_status' => null, 'transfer_deal' => '{"agent":"X"}'] + $input] as $wrong) {
            try {
                $workflow->create($editor, $wrong);
                $this->fail('refused: '.json_encode($wrong));
            } catch (ValidationException $e) {
                $this->assertNotSame([], $e->errors());
            }
        }
        $this->assertSame(0, Article::query()->count());

        // The newsroom's account writes what its gates have proved; no person sets the end of a transfer by hand.
        $sealed = ['transfer_status' => 'deal-sealed', 'transfer_deal' => TransferMirror::encode(['player' => 'Dayo Testman'])] + $input;
        $refused = function (\Closure $write) {
            try {
                $write();
                $this->fail('a person set the end of a transfer');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('only with its proof', implode(' ', $e->validator->errors()->all()));
            }
        };
        foreach ([$sealed, ['transfer_status' => null] + $sealed, ['football_format' => 'breaking-news', 'transfer_status' => 'deal-collapsed'] + $sealed] as $end) {
            $refused(fn () => $workflow->create($editor, $end));
        }
        $report = $workflow->create($editor, ['football_format' => 'breaking-news', 'transfer_status' => 'interest'] + $input);
        $refused(fn () => $workflow->update($editor, $report, ['football_format' => 'deal-sealed', 'transfer_status' => 'deal-sealed'], $report->revision));

        // A story that has it keeps it when a person edits the words, loses it when he takes it off, and its facts are not his to change.
        $story = $workflow->create($this->desk, $sealed);
        $story = $workflow->update($editor, $story, ['title' => 'A move, in better words'] + $workflow->currentInput($story), $story->revision);
        $this->assertSame('deal-sealed', $story->transfer_status);
        $refused(fn () => $workflow->update($editor, $story, ['transfer_deal' => TransferMirror::encode(['player' => 'Bola Sample'])], $story->revision));
        $gone = $workflow->update($editor, $story, ['football_format' => null, 'transfer_status' => null, 'transfer_deal' => null], $story->revision);
        $this->assertNull($gone->transferSign());
        $this->expectException(ValidationException::class);
        $workflow->update($editor, $gone, ['football_format' => 'deal-sealed', 'transfer_status' => 'negotiations'], $gone->revision);
    }

    public function test_an_older_version_never_brings_deal_sealed_back(): void
    {
        $workflow = app(ArticleWorkflow::class);
        $story = $this->publish($this->verifiedPackage($this->sealed()));
        $sealed = $story->revisions()->latest('id')->first();
        $this->assertSame('deal-sealed', $sealed->snapshot['transfer_status']);
        $this->publish($this->verifiedPackage(['change' => ['story' => $story->id, 'revision' => (int) $story->fresh()->revision, 'type' => 'correction', 'note' => 'An earlier version was wrong about the club.'], 'format' => 'breaking-news'] + self::PLAY));
        $now = $story->fresh();

        $back = $workflow->restore($this->staff(), $now, $sealed, $now->revision);
        $this->assertSame('Northgate Athletic sign Dayo Testman from Harbour Rovers', $back->title, 'the words come back');
        $this->assertSame(['breaking-news', null, null], [$back->football_format, $back->transfer_status, $back->transfer_deal], 'the end of the transfer does not');
        $this->assertSame('report', $back->transferSign());

        // The other way round the story keeps what it says now, too.
        $other = $workflow->create($this->desk, ['category_id' => $this->section->id, 'title' => 'x', 'excerpt' => 'x', 'body' => 'x', 'kind' => 'news', 'status' => 'draft', 'football_format' => 'transfer-radar', 'transfer_status' => 'medical']);
        $first = $other->revisions()->sole();
        $done = $workflow->update($this->desk, $other, ['football_format' => 'deal-sealed', 'transfer_status' => 'deal-sealed'], $other->revision);
        $this->assertSame('deal-sealed', $workflow->restore($this->staff(), $done, $first, $done->revision)->transfer_status);
    }

    public function test_another_section_drops_the_facts_of_a_transfer_and_an_older_version_does_not_bring_them_back(): void
    {
        $workflow = app(ArticleWorkflow::class);
        $editor = $this->staff();
        $story = $workflow->create($editor, ['category_id' => $this->section->id, 'title' => 'A move', 'excerpt' => 'x', 'body' => 'x', 'kind' => 'news', 'status' => 'draft',
            'football_format' => 'transfer-radar', 'transfer_status' => 'interest', 'transfer_deal' => TransferMirror::encode(['to' => 'Northgate Athletic', 'player' => 'Dayo Testman'])]);
        $first = $story->revisions()->sole();
        $this->assertSame(['player' => 'Dayo Testman', 'to' => 'Northgate Athletic'], $story->deal());

        // An editor's form does not send these fields: they stay with the story, and go when it moves elsewhere.
        $edited = $workflow->update($editor, $story, ['title' => 'A move, perhaps'], $story->revision);
        $this->assertSame('interest', $edited->transfer_status);
        $moved = $workflow->update($editor, $edited, ['category_id' => $this->category('business')->id], $edited->revision);
        $this->assertSame([null, null, null], [$moved->football_format, $moved->transfer_status, $moved->transfer_deal]);

        $back = $workflow->restore($editor, $moved, $first, $moved->revision);
        $this->assertSame([$this->section->id, null, null, [], ArticleStatus::Draft], [$back->category_id, $back->football_format, $back->transfer_status, $back->deal(), $back->status]);
    }
}
