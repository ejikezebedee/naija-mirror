<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductLabel;
use App\Models\ProductPriceStep;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopMaker;
use App\Models\ShopOrder;
use App\Models\SizeChart;
use App\Services\Shop\Legal\PriceMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 17: what must stand beside a product. The owner fills it in; the site invents nothing. */
class ShopLabelsTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    private function sells(): void
    {
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['USD' => 500, 'NGN' => 200000], 'abroad' => ['USD' => 2500, 'NGN' => 2500000]]);
    }

    private function label(Product $shirt, array $with = []): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.label.update', $shirt), $with + ['send' => 'all']);
    }

    private function guest(): static
    {
        auth()->logout();
        $this->flushSession();

        return $this;
    }

    public function test_a_size_table_shows_centimetres_and_inches_and_the_owners_own_sizes(): void
    {
        $this->sells();
        $shirt = $this->shirt(['other_prices' => ['NGN' => 1500000]]);
        $this->signIn($this->staff(Role::Owner));
        $this->post(route('admin.shop.sizes.store'), ['name' => 'Example table', 'measured' => 'body', 'table' => "Size; EU; Chest (cm); Length (in)\nM; 48; 96–100; 28\nL; 52; 101,5; "])->assertSessionHasNoErrors();
        $chart = SizeChart::query()->sole();
        $this->assertSame("Size; EU; Chest (cm); Length (in)\nM; 48; 96-100; 28\nL; 52; 101.5; ", $chart->text());
        $this->label($shirt, ['size_chart_id' => $chart->id])->assertSessionHasNoErrors();
        $this->guest()->get($shirt->url())->assertOk()->assertSee('Measured on the body')->assertSeeInOrder(['EU', 'Chest', 'Length', 'M', '48', '96–100 cm', '37.8–39.4 in', '71.1 cm', '28 in', 'L', '52', '101.5 cm', '40 in']);

        $this->signIn($this->staff(Role::Owner));
        foreach (["Size; Chest (cm)\nM; wide" => 'is not a measurement', "Size; EU\nM; 48; 50" => 'same number of columns', "Size; EU\nM; 48\nM; 50" => 'there twice', 'Size; EU' => 'one size on each line'] as $wrong => $why) {
            $this->post(route('admin.shop.sizes.store'), ['name' => 'Wrong', 'measured' => 'body', 'table' => $wrong])->assertSessionHasErrors('table');
            $this->assertStringContainsString($why, session('errors')->first('table'));
        }
        $this->get(route('admin.shop.sizes'))->assertOk()->assertSee('Example table (1 product)');
        $this->delete(route('admin.shop.sizes.destroy', $chart))->assertSessionHasNoErrors();
        $this->assertNull($shirt->label()->firstOrFail()->size_chart_id);
    }

    public function test_fibres_add_up_and_stand_in_the_order_the_rule_asks_for(): void
    {
        $this->sells();
        $shirt = $this->shirt(['specs' => ['material' => 'Old free words', 'origin' => 'Portugal']]);
        $this->guest()->get($shirt->url())->assertSee('Old free words')->assertDontSee('Made of');
        $this->label($shirt, ['fibres' => [['name' => 'Elastane', 'percent' => '5'], ['name' => 'Cotton', 'percent' => '95 %']], 'animal_parts' => '1', 'care' => ['wash' => '30', 'iron' => 'inside']])->assertSessionHasNoErrors();
        $this->guest()->get($shirt->url())->assertSeeInOrder(['Made of', '95%', 'Cotton', '5%', 'Elastane', 'Contains non-textile parts of animal origin', 'Wash at 30 °C', 'Iron on low heat, inside out, not on the print', 'Portugal'])->assertDontSee('Old free words');

        foreach ([[['name' => 'Cotton', 'percent' => '90']], [['name' => 'Cotton', 'percent' => '80'], ['name' => 'Other fibres', 'percent' => '20']], [['name' => 'Soft stuff', 'percent' => '100']],
            [['name' => 'Cotton', 'percent' => '100'], ['name' => 'Wool', 'percent' => '100', 'part' => 'Sleeves']]] as $wrong) {
            $this->label($shirt, ['fibres' => $wrong])->assertSessionHasErrors('fibres');
        }
        $this->assertSame('Cotton', $shirt->label()->firstOrFail()->fibres[0]['fibres'][0]['name'], 'a mistake changes nothing');
        $this->label($shirt, ['fibres' => [['name' => 'Cotton', 'percent' => '100', 'part' => 'Front'], ['name' => 'Wool', 'percent' => '100', 'part' => 'Sleeves']]])->assertSessionHasNoErrors();
        $this->guest()->get($shirt->url())->assertSeeInOrder(['Front', '100%', 'Cotton', 'Sleeves', '100%', 'Wool']);
    }

    public function test_buyers_read_who_made_it_and_the_safety_information_also_in_german(): void
    {
        $this->sells();
        $shirt = $this->shirt();
        $this->signIn($this->staff(Role::Owner));
        $this->post(route('admin.shop.makers.store'), ['name' => 'Example Maker', 'address' => "1 Example Road\nLagos", 'country' => 'NG', 'contact' => 'maker@example.com'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.makers.store'), ['name' => 'Example GmbH', 'address' => 'Beispielweg 2', 'country' => 'DE', 'contact' => 'https://example.com/contact'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.makers.store'), ['name' => 'No contact', 'address' => 'Somewhere', 'country' => 'DE', 'contact' => 'javascript:alert(1)'])->assertSessionHasErrors('contact');
        [$maker, $eu] = [ShopMaker::query()->where('country', 'NG')->sole(), ShopMaker::query()->where('country', 'DE')->sole()];
        $this->label($shirt, ['maker_id' => $maker->id, 'responsible_id' => $maker->id])->assertSessionHasErrors('responsible_id');
        $this->label($shirt, ['maker_id' => $maker->id, 'warnings' => 'Keep away from fire.', 'no_warnings' => '1'])->assertSessionHasErrors('no_warnings');
        $this->label($shirt, ['maker_id' => $maker->id])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.label', $shirt))->assertSee('fibres; who answers for it in the EU; safety information, or that none is needed');
        $this->label($shirt, ['maker_id' => $maker->id, 'responsible_id' => $eu->id, 'identifier' => 'TS-1 <b>', 'warnings' => 'Keep away from fire.', 'warnings_de' => 'Von Feuer fernhalten.', 'fibres' => [['name' => 'Cotton', 'percent' => '100']]])->assertSessionHasNoErrors();
        $this->assertSame([], $shirt->label()->firstOrFail()->lacksForEu());
        $this->guest()->get($shirt->url())->assertSeeInOrder(['Manufacturer', 'Example Maker', '1 Example Road', 'Nigeria', 'maker@example.com', 'Responsible in the European Union', 'Example GmbH', 'Germany', 'https://example.com/contact', 'TS-1 &lt;b&gt;', 'Safety information', 'Keep away from fire.', 'Von Feuer fernhalten.'], false);

        $this->signIn($this->staff(Role::Owner))->delete(route('admin.shop.makers.destroy', $eu))->assertSessionHasErrors('maker');
        $this->signIn($this->staff(Role::Author))->get(route('admin.shop.label', $shirt))->assertForbidden();
        $this->get(route('admin.shop.makers'))->assertForbidden();
    }

    public function test_a_product_goes_only_where_the_owner_sends_it(): void
    {
        $this->sells();
        $shirt = $this->shirt(['other_prices' => ['NGN' => 1500000]]);
        $this->label($shirt, ['send' => 'only', 'countries' => 'Atlantis'])->assertSessionHasErrors('countries');
        $this->label($shirt, ['send' => 'not', 'countries' => ''])->assertSessionHasErrors('countries');
        $this->label($shirt, ['send' => 'not', 'countries' => 'EU, uk; Ghana'])->assertSessionHasNoErrors();
        $label = $shirt->label()->firstOrFail();
        $this->assertCount(29, $label->countries['countries']);
        $this->guest()->get($shirt->url())->assertSeeInOrder(['We do not send this to:', 'European Union', 'Ghana', 'United Kingdom']);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('We do not send this to');
        $to = fn (string $country) => $this->post('/cart/checkout', ['name' => 'Ada Obi', 'country' => $country, 'street' => '1 Example Street', 'city' => 'Example', 'postcode' => '10115', 'phone' => '+234 800', 'email' => 'ada@example.com', 'currency' => 'NGN', 'choices' => '1']);
        $to('DE')->assertSessionHasErrors('country');
        $this->assertSame('We do not send Example shirt to this country. Take it out of your cart, or choose another address.', session('errors')->first('country'));
        $this->assertSame(0, ShopOrder::query()->count());
        $to('KE')->assertSessionHasNoErrors();
        $this->assertSame(1, ShopOrder::query()->count());
        $label->update(['countries' => ['only' => true, 'countries' => ['NG']]]);
        $this->assertTrue($label->goesTo('NG'));
        $this->assertFalse($label->goesTo('KE'));
    }

    private function costs(Product $shirt, int $minor): void
    {
        $shirt->update(['price_minor' => $minor]);
    }

    public function test_a_reduced_price_names_the_lowest_price_of_the_thirty_days_before(): void
    {
        $this->sells();
        $this->travelTo('2027-01-01 10:00:00');
        $shirt = $this->shirt(['price_minor' => 3000]);
        ProductLabel::query()->create(['product_id' => $shirt->id, 'show_reduced' => true]);
        $this->travelTo('2027-02-01 10:00:00');
        $this->costs($shirt, 2500);
        $this->travelTo('2027-02-10 10:00:00');
        $this->costs($shirt, 4000);
        $this->travelTo('2027-02-20 10:00:00');
        $this->assertNull(PriceMemory::before($shirt->refresh(), 'USD'), 'it went up');
        $this->costs($shirt, 2000);
        $shirt = $shirt->fresh();
        $this->assertSame(2500, PriceMemory::before($shirt, 'USD'), 'not the 40 dollars of the last days');
        $this->get($shirt->url())->assertSee('Reduced. The lowest price in the 30 days before was $25.');
        $this->get('/shop')->assertSee('Reduced. The lowest price in the 30 days before was $25.');
        $this->travelTo('2027-03-23 10:00:00');
        $this->assertNull(PriceMemory::before($shirt, 'USD'), 'after 30 days it is the usual price');
        $this->travelTo('2027-02-21 10:00:00');
        $shirt->label()->firstOrFail()->update(['show_reduced' => false]);
        $this->assertNull(PriceMemory::before($shirt->fresh(), 'USD'), 'only when the owner wants to say it');
    }

    public function test_a_price_that_was_lower_before_is_never_called_reduced(): void
    {
        $this->travelTo('2027-01-01 10:00:00');
        $shirt = $this->shirt(['price_minor' => 2000]);
        ProductLabel::query()->create(['product_id' => $shirt->id, 'show_reduced' => true]);
        $this->travelTo('2027-02-01 10:00:00');
        $this->costs($shirt, 4000);
        $this->travelTo('2027-02-05 10:00:00');
        $this->costs($shirt, 2000);
        $this->assertNull(PriceMemory::before($shirt->fresh(), 'USD'));
        $this->assertStringContainsString('it cost the same or less', PriceMemory::explain($shirt->fresh())[0]);
    }

    public function test_nothing_is_said_when_the_history_is_not_sure(): void
    {
        $this->travelTo('2027-01-01 10:00:00');
        $shirt = $this->shirt(['price_minor' => 3000]);
        ProductLabel::query()->create(['product_id' => $shirt->id, 'show_reduced' => true]);
        // As after the release: the product is older than its history.
        Product::query()->whereKey($shirt->id)->update(['created_at' => '2026-06-01 10:00:00']);
        $this->travelTo('2027-01-10 10:00:00');
        $this->costs($shirt, 2000);
        $this->assertNull(PriceMemory::before($shirt->fresh(), 'USD'));
        $this->assertStringContainsString('only since 1 January 2027', PriceMemory::explain($shirt->fresh())[0]);
        // Enough history now, but a discount for everybody made it cheaper in between.
        Product::query()->whereKey($shirt->id)->update(['created_at' => '2027-01-01 10:00:00']);
        $this->assertSame(3000, PriceMemory::before($shirt->fresh(), 'USD'));
        ShopDiscount::query()->create(['name' => 'Example days', 'code' => null, 'kind' => 'percent', 'percent' => 50, 'active' => true, 'starts_at' => '2027-01-05 10:00:00', 'ends_at' => '2027-01-06 10:00:00']);
        $this->assertNull(PriceMemory::before($shirt->fresh(), 'USD'));
        $this->assertStringContainsString('a discount without a code', PriceMemory::explain($shirt->fresh())[0]);
    }

    public function test_every_way_to_change_or_hide_a_product_writes_the_price_down(): void
    {
        $shirt = $this->shirt();
        $steps = fn () => ProductPriceStep::query()->where('product_id', $shirt->id)->orderBy('id')->get()->map(fn ($s) => $s->prices)->all();
        $this->signIn($this->staff(Role::Owner));
        $this->post(route('admin.shop.products.together'), ['products' => [$shirt->id], 'do' => 'hide'])->assertSessionHasNoErrors();
        $shirt->refresh()->update(['price_minor' => 900]);
        $this->assertSame([['USD' => 1000], null], $steps(), 'nobody saw the price of a hidden product');
        $shirt->update(['publish_at' => now()->subMinute()]);
        $this->artisan('shop:publish-due')->assertSuccessful();
        $this->assertSame([['USD' => 1000], null, ['USD' => 900]], $steps());
        $shirt->refresh()->setLeft('M', 3);
        $this->assertCount(3, $steps(), 'the numbers left are no price');
        $this->expectException(LogicException::class);
        ProductPriceStep::query()->firstOrFail()->update(['prices' => ['USD' => 1]]);
    }
}
