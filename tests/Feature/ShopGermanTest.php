<?php

namespace Tests\Feature;

use App\Models\ProductLabel;
use App\Models\ProductRecall;
use App\Models\Setting;
use App\Models\ShopMaker;
use App\Models\ShopOrder;
use App\Models\ShopTicket;
use App\Models\SizeChart;
use App\Services\ContentCache;
use App\Services\Shop\Customers;
use App\Services\Shop\Legal\Care;
use App\Services\Shop\Legal\Fibres;
use App\Services\Shop\Legal\Markets;
use App\Services\Shop\Returns\Returns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ReadsPhrases;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 17: a buyer who reads German finds every fixed sentence of the shop in our own words, not a machine's. */
class ShopGermanTest extends TestCase
{
    use ReadsPhrases, RefreshDatabase, TakesReturns;

    /** @var array<string, list<string>> */
    private array $seen = [];

    private function look(string $page): void
    {
        $html = (string) $this->get($page)->assertOk()->getContent();
        // The same page says other things after every step.
        $this->seen[$page] = [...$this->seen[$page] ?? [], ...$this->sentences($html), ...$this->sentences($html, '//title')];
    }

    public function test_every_fibre_and_every_word_about_washing_is_there_in_german(): void
    {
        $words = [...Fibres::NAMES, ...array_merge(...array_map(fn (array $c) => array_values($c[1]), array_values(Care::CHOICES)))];
        $this->assertSame([], array_values(array_filter($words, fn (string $one) => $this->phrase('de', $one) === null)));
        // The names of the German text of Regulation (EU) No 1007/2011, Annex I. "Acryl" is not one of them.
        $this->assertSame(['Baumwolle', 'Polyacryl', 'Elasthan', 'Polychlorid', 'Sonstige Fasern'], array_map(fn (string $one) => $this->phrase('de', $one), ['Cotton', 'Acrylic', 'Elastane', 'Chlorofibre', 'Other fibres']));
        $this->assertSame('Enthält nichttextile Teile tierischen Ursprungs', $this->phrase('de', 'Contains non-textile parts of animal origin'));
    }

    /**
     * The words between single quotes that a buyer can read, and that no sentence of our lists has.
     *
     * @param  list<string>  $files
     * @param  list<string>  $lists
     * @param  list<string>  $not
     * @return list<string>
     */
    private function unknown(array $files, string $what, array $lists, array $not = []): array
    {
        $keys = implode("\n", array_merge(...array_map(fn (string $list) => array_keys(json_decode((string) file_get_contents(public_path("assets/phrases/$list.json")), true)), $lists)));
        $found = [];
        foreach ($files as $file) {
            $this->assertGreaterThan(0, preg_match_all($what, (string) file_get_contents(base_path($file)), $said), $file);
            array_push($found, ...$said[1]);
        }

        return array_values(array_filter(array_unique($found), fn (string $one) => ! in_array($one, $not, true) && ! str_contains($keys, trim($one))));
    }

    public function test_every_answer_to_a_form_is_there_in_german(): void
    {
        $files = ['app/Http/Controllers/Public/CartController.php', 'app/Http/Controllers/Public/ShopTicketController.php', 'app/Http/Controllers/Public/ShopReturnController.php', 'app/Http/Controllers/Public/StudioController.php',
            'app/Services/Shop/Care/CareFiles.php', 'app/Services/Shop/Totals.php', 'app/Services/Studio/DesignContent.php'];
        $this->assertSame([], $this->unknown($files, "/'([A-Z“][^'\\\\\n]*[a-z][.?])'/u", ['de', 'studio-de'],
            // The first is asked for below with a field in it, the other is a fault for the programmer that no buyer reads.
            ['Fill in the :attribute of the bill, or leave its whole address empty.', 'There is no price for this place.']));
        foreach (Customers::NAMES as $name) {
            $this->assertNotNull($this->phrase('de', $name), $name);
        }
        $this->assertSame('Bitte füllen Sie dieses Feld aus: Straße und Hausnummer.', $this->phrase('de', 'The street address field is required.'));
        foreach (['Fill in the street of the bill, or leave its whole address empty.', 'The smallest order is ₦5,000, without delivery.', 'The code TEN is for other products.', 'The code TEN does not count in US dollar.', 'The code TEN needs an order of ₦5,000 or more, without delivery.', 'You opened the payment page of another order with the discount “Ten”, and it is for one order. Nothing was charged. Pay for that order, or order again without the discount.', 'You can take 3 at most. You have 2 in your cart.', 'Write a phone number with its country code, like +234 000 0000000.'] as $said) {
            $this->assertNotNull($this->phrase('de', $said), $said);
        }
        $this->assertSame('Diese Postleitzahl passt nicht zum gewählten Land. Dort sieht sie so aus: 10115.', $this->phrase('de', 'This postcode does not fit the country you chose. There it looks like 10115.'));
    }

    public function test_the_design_studio_and_everything_its_script_says_is_there_in_german(): void
    {
        $shirt = $this->shirt(['studio' => ['colour' => '#ffffff', 'areas' => ['front' => ['w' => 300, 'h' => 400, 'bleed' => 3, 'safe' => 10]], 'min_dpi' => 150, 'min_text' => 5, 'min_line' => 0.5, 'extra' => ['USD' => 500]]]);
        $html = (string) $this->get('/shop/'.$shirt->slug.'/design')->assertOk()->getContent();
        $missing = array_filter($this->sentences($html), fn (string $one) => ! in_array($one, ['Example shirt', 'XL', 'XXL'], true) && $this->phrase('studio-de', $one) === null && $this->phrase('de', $one) === null);
        $this->assertSame([], array_values($missing));
        // Names of keys, of the font on the page and of headers are no words for people.
        $script = $this->unknown(['public/assets/studio.js'], "/'((?:[A-Z][a-z]| [a-z]{2})[^'<>\n]*)'/u", ['studio-de', 'de'], ['Backspace', 'Escape', 'Content-Type', 'Naija', 'My design', 'Your text', 'Move to the ', ' from top to bottom', ' from left to right']);
        $this->assertSame([], $script);
        foreach (['Move to the left' => 'Nach links', 'Move to the middle from left to right' => 'In die Mitte zwischen links und rechts', 'Front: “Naija” is too small to print well.' => 'Vorderseite: “Naija” ist zu klein, um gut gedruckt zu werden.', 'Back: Picture is very close to the edge.' => 'Rückseite: Bild liegt sehr nah am Rand.',
            'Box: 12 mm from the left, 20 mm from the top' => 'Kasten: 12 mm von links, 20 mm von oben', 'Box: 2 from the top of 3' => 'Kasten: 2. von oben, insgesamt 3', 'Backward' => 'Nach hinten', 'Lock' => 'Sperren', 'Sure? Press again to delete Mine' => 'Sicher? Drücken Sie noch einmal, um Mine zu löschen'] as $english => $german) {
            $this->assertSame($german, $this->phrase('studio-de', $english));
        }
        // A press that deletes something asks first in every language, so the script may not look at the words on the page.
        $this->assertDoesNotMatchRegularExpression('/textContent (===|!==) \'/', (string) file_get_contents(public_path('assets/studio.js')));
    }

    public function test_every_sentence_of_the_shop_is_there_in_german(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->rules(['days' => 14, 'pays' => 'buyer', 'pays_fault' => 'shop']);
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['USD' => 500, 'EUR' => 500, 'NGN' => 200000], 'abroad' => ['USD' => 2500, 'EUR' => 2500, 'NGN' => 2500000]]);
        Setting::put('shop.terms', 'Beispieltext');
        $shirt = $this->shirt(['description' => 'Beispieltext', 'other_prices' => ['EUR' => 1000, 'NGN' => 1500000], 'options' => ['M' => 2, 'L' => 10, 'XL' => 0], 'size_guide' => ['M' => [52, 72], 'L' => [55, 74]], 'details' => 'Beispieltext']);
        $this->shirt(['slug' => 'soon', 'price_minor' => null, 'options' => null]);
        $this->shirt(['slug' => 'gone', 'options' => ['M' => 0]]);
        $this->look('/shop');
        $this->look('/shop/'.$shirt->slug);
        $chart = SizeChart::query()->create(['name' => 'Beispieltext', 'measured' => 'body', 'columns' => [['name' => 'Beispieltext', 'unit' => 'cm']], 'sizes' => [['size' => 'M', 'cells' => ['96-100']]]]);
        $eu = ShopMaker::query()->create(['name' => 'Beispieltext', 'address' => 'Beispieltext', 'country' => 'DE', 'contact' => 'maker@example.com']);
        $maker = ShopMaker::query()->create(['name' => 'Beispieltext', 'address' => 'Beispieltext', 'country' => 'NG', 'contact' => 'maker@example.com']);
        $label = ProductLabel::query()->create(['product_id' => $shirt->id, 'size_chart_id' => $chart->id, 'maker_id' => $maker->id, 'responsible_id' => $eu->id, 'identifier' => 'Beispieltext', 'animal_parts' => true, 'warnings' => 'Beispieltext', 'show_reduced' => true,
            'fibres' => [['part' => null, 'fibres' => [['name' => 'Cotton', 'percent' => 95], ['name' => 'Elastane', 'percent' => 5]]]], 'care' => ['wash' => '30'], 'countries' => ['only' => true, 'countries' => ['DE', 'NG']]]);
        $this->travel(5)->days();
        $shirt->update(['price_minor' => 900, 'other_prices' => ['EUR' => 900, 'NGN' => 1400000]]);
        $this->look('/shop/'.$shirt->slug);
        $chart->update(['measured' => 'garment']);
        $label->update(['countries' => ['only' => false, 'countries' => ['GH', ...Markets::EU]]]);
        app(ContentCache::class)->bump();
        $this->look('/shop/'.$shirt->slug);
        $label->update(['countries' => null]);
        $this->look('/shop/soon');
        $this->look('/shop/gone');
        $this->look('/shop/help');
        $this->look('/shop/withdraw');
        $this->look('/cart');
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2]);
        $this->look('/cart');
        $this->put('/cart', ['later' => $shirt->id.'|M']);
        $this->look('/cart');
        $this->post('/cart/checkout', ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800', 'email' => 'ada@example.com', 'currency' => 'NGN', 'choices' => '1'])->assertSessionHasNoErrors();
        $unpaid = ShopOrder::query()->sole();
        $this->look('/shop/order/'.$unpaid->uuid);
        $unpaid->update(['status' => 'cancelled']);
        $this->look('/shop/order/'.$unpaid->uuid);
        $order = $this->bought($shirt, ['M' => 2, 'L' => 1]);
        $at = '/shop/order/'.$order->uuid;
        $this->look($at);
        $this->look($at.'/withdraw');
        $order = $this->delivered($order);
        $this->look($at);
        $this->look($at.'/return');
        $return = $this->returned($order, [$order->items->first()->id => 1], ['reason' => 'faulty']);
        $show = $at.'/return/'.$return->uuid;
        $this->look($show);
        $this->assertTrue(app(Returns::class)->approve($return, true, null, $this->staff(\App\Enums\Role::Owner)));
        $this->look($show);
        $this->look($show.'/label');
        $this->assertTrue(app(Returns::class)->withdraw($order->number(), 'ada@example.com', (string) Str::uuid()) !== null);
        $this->look($show);
        $this->look($at);
        $this->look($at.'/question');
        $this->post($at.'/question', ['subject' => 'Beispieltext', 'message' => 'Beispieltext', 'form' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $ticket = ShopTicket::query()->latest('id')->firstOrFail();
        $this->look('/shop/ticket/'.$ticket->uuid);
        foreach (['waiting', 'solved'] as $status) {
            $ticket->update(['status' => $status]);
            $this->look('/shop/ticket/'.$ticket->uuid);
        }
        $this->look('/shop/recalls');
        $recall = ProductRecall::query()->create(['product_id' => $shirt->id, 'product_name' => $shirt->name, 'kind' => 'recall', 'status' => 'published', 'published_at' => now(), 'sizes' => ['M'], 'sold_from' => '2026-12-01', 'sold_until' => now()->addMonth()->toDateString(), 'identifier' => 'Beispieltext',
            'hazard' => 'Beispieltext', 'todo' => 'Beispieltext', 'remedies' => ['repair', 'replace', 'refund'], 'phone' => '+49 800 000000']);
        app(ContentCache::class)->bump();
        $this->look('/shop/recalls');
        $this->look($at);
        $recall->update(['kind' => 'warning', 'remedies' => ['repair']]);
        app(ContentCache::class)->bump();
        $this->look('/shop/recalls');

        $known = ['Example shirt', 'Beispieltext', 'Ada Obi', '1 Example Street', 'Enugu', 'Nigeria', 'ada@example.com', '2 Example Road', 'Example Shop', 'Lagos', 'Example words of the buyer.'];
        $missing = [];
        foreach ($this->seen as $page => $sentences) {
            foreach ($sentences as $sentence) {
                // Names, addresses, sizes and numbers stay as they are.
                $own = preg_match('/[a-z]{3}/i', str_replace($known, '', $sentence)) !== 1;
                if (! $own && $this->phrase('de', $sentence) === null) {
                    $missing[$sentence] = (string) preg_replace('/[0-9a-f-]{36}/', '*', $page);
                }
            }
        }
        if (($list = getenv('PHRASES_TO')) !== false) {
            file_put_contents($list, json_encode($missing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $this->assertSame('Zahlungspflichtig bestellen', $this->phrase('de', 'Pay ₦32,000'), 'the button that binds the buyer says so');
        $this->assertNull($this->phrase('de', 'Voice of Nigeria'), 'a name is not a count');
        $this->assertSame('1 von 2', $this->phrase('de', '1 of 2'));
        $this->assertSame([], array_slice($missing, 0, 20), count($missing).' sentences are not in public/assets/phrases/de.json');
    }
}
