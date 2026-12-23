<?php

namespace Tests\Feature\Newsroom;

use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\PackageRules;
use App\Services\Newsroom\TextChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Live on 23 December 2026: a Spanish page wrote "14.000 familias" for fourteen thousand. A source that says its page is
 * not in English ("english": false) has its numbers read the way such pages write them.
 */
class ForeignNumbersTest extends TestCase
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

    private function g4(string $sentence, string $excerpt, ?bool $english): string
    {
        $p = $this->validPackage(['body' => self::BODY."\n\n".$sentence]);
        $p['sources'][] = ['id' => 'S9', 'excerpt' => $excerpt] + ($english === null ? [] : ['english' => $english]) + $p['sources'][0];

        return implode(' | ', $this->gates->g4Traceability($p)->reasons);
    }

    public function test_numbers_are_read_the_way_the_page_writes_them(): void
    {
        foreach ([
            'Hay 14.000 familias' => 'Hay 14,000 familias',
            'Hay 14.000.' => 'Hay 14,000.',
            'costó 1.234.567,89 euros' => 'costó 1,234,567.89 euros',
            'llegó a 9,5 metros' => 'llegó a 9.5 metros',
            'subió 0,125 puntos' => 'subió 0.125 puntos',
            'un 9,5 % más' => 'un 9.5 % más',
            "touché 160\u{202F}000 personnes" => 'touché 160,000 personnes',
            'soit 1 234,5 tonnes' => 'soit 1,234.5 tonnes',
            'fast 1’250 Menschen' => 'fast 1,250 Menschen',
            'um 1.234,5 % gestiegen' => 'um 1,234.5 % gestiegen',
            // A number of millions proves neither 1,500 nor 1.5.
            'costó 1.500 millones de euros' => 'costó ? millones de euros',
            'unas 9,5 mil personas' => 'unas ? mil personas',
            'coûte 5 milliards' => 'coûte ? milliards',
            'rund 2,3 Mio. Euro' => 'rund ? Mio. Euro',
            'son 30 mil millones' => 'son ? mil millones',
        ] as $written => $english) {
            $this->assertSame($english, TextChecks::englishNumbers($written));
        }
    }

    public function test_numbers_already_written_the_english_way_and_dates_stay(): void
    {
        foreach (['Hay 14,000 familias', 'llegó a 9.5 metros', 'mutane 1,234,567', 'costó $1.375 billion', 'costó $1.375bn', 'subió 4.125 por ciento', 'plus 4.125 pour cent', 'hay 14 milicianos', 'subió 4.125 %', 'el 22.12.2026', 'en 2025 160 personas', 'ganó 0.125', 'son 5, 6 y 7'] as $text) {
            $this->assertSame($text, TextChecks::englishNumbers($text));
        }
    }

    public function test_short_forms_of_millions_prove_nothing(): void
    {
        foreach ([
            'custou R$ 1.500 mi' => 'custou R$ ? mi',
            'custou R$ 1,5 bi em 2025' => 'custou R$ ? bi em 2025',
            'soma R$ 2,1 tri.' => 'soma R$ ? tri.',
            'costó 1.500 mill. de euros' => 'costó ? mill. de euros',
            'USD 1.500 MM' => 'USD ? MM',
            'coûte 1,5 Md€' => 'coûte ? Md€',
            'coûte 2,5 Mds d’euros' => 'coûte ? Mds d’euros',
            'rund 1.500 Mia. Euro' => 'rund ? Mia. Euro',
            'vale 1.500 mld' => 'vale ? mld',
            'vale 1.500 mln di euro' => 'vale ? mln di euro',
            'kostar 1.500 miljoner' => 'kostar ? miljoner',
            'kostar 3 miljarder' => 'kostar ? miljarder',
            'costó 1.500-millones' => 'costó ?-millones',
            'costó 1.500  millones' => 'costó ?  millones',
            'son 2 trillones' => 'son ? trillones',
            'cayeron 9,5 mm' => 'cayeron 9.5 mm',
            'costó 1.500 M€' => 'costó 1,500 M€',
            'cayeron 120 mm' => 'cayeron 120 mm',
            'subió 14 minutos' => 'subió 14 minutos',
            'hay 3 bicicletas' => 'hay 3 bicicletas',
            'costó $1.5M' => 'costó $1.5M',
        ] as $written => $english) {
            $this->assertSame($english, TextChecks::englishNumbers($written));
        }
        $this->assertStringContainsString('"1,500"', $this->g4('It cost 1,500.', 'Custou R$ 1.500 mi ao governo', false));
    }

    public function test_a_story_may_give_the_number_of_a_foreign_page_in_the_english_form(): void
    {
        $this->assertSame('', $this->g4('It displaced 14,000 families.', 'Hay 14.000 familias desplazadas', false));
        $this->assertSame('', $this->g4('The river reached 9.5 metres.', 'El río llegó a 9,5 metros', false));
    }

    public function test_the_foreign_form_or_half_of_it_is_refused(): void
    {
        foreach (['14.000', '14'] as $figure) {
            $this->assertStringContainsString('"'.$figure.'"', $this->g4("It displaced $figure families.", 'Hay 14.000 familias desplazadas', false));
        }
        $this->assertStringContainsString('"9"', $this->g4('The river reached 9 metres.', 'El río llegó a 9,5 metros', false));
    }

    public function test_a_number_of_millions_does_not_prove_thousands(): void
    {
        $this->assertStringContainsString('"1,500"', $this->g4('It cost 1,500.', 'Costó 1.500 millones de euros', false));
    }

    public function test_an_english_page_is_read_as_before(): void
    {
        foreach ([true, null] as $english) {
            $this->assertStringContainsString('"14,000"', $this->g4('It displaced 14,000 families.', 'Some 14.000 families left', $english));
            $this->assertSame('', $this->g4('It weighs 14.000 tonnes.', 'It weighs 14.000 tonnes', $english));
        }
    }

    public function test_the_package_may_say_that_a_page_is_not_in_english(): void
    {
        foreach ([[false, true], [true, true], ['maybe', false]] as [$value, $passes]) {
            $p = $this->validPackage();
            $p['sources'][0]['english'] = $value;
            try {
                PackageRules::validate($p);
                $errors = [];
            } catch (ValidationException $e) {
                $errors = array_keys($e->errors());
            }
            $this->assertSame($passes ? [] : ['sources.0.english'], $errors, (string) json_encode($value));
        }
    }
}
