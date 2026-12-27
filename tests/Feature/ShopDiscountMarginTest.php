<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\Setting;
use App\Models\ShopDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** COM-21-023: a discount that sells something below the lowest margin the owner typed is stopped until the owner says "all the same". */
class ShopDiscountMarginTest extends TestCase
{
    use KeepsBooks, RefreshDatabase;

    private const STOPS = 'With this discount you would sell these below the lowest margin you typed: ';

    private function discount(array $with = [], ?ShopDiscount $one = null, Role $role = Role::Owner): TestResponse
    {
        $this->signIn($this->staff($role));

        return $this->call($one === null ? 'POST' : 'PUT', $one === null ? route('admin.shop.discounts.store') : route('admin.shop.discounts.update', $one), $with + ['name' => 'Example '.uniqid(), 'kind' => 'percent', 'percent' => 10, 'scope' => 'all', 'active' => '1']);
    }

    /** The example shirt costs the buyer 20.00 and cost us 12.00, so it earns 40%. */
    private function shirtCosts(int $minor = 1200): Product
    {
        $this->bought(5, $minor);
        Setting::put('shop.margin.lowest', 3000);

        return $this->shirt;
    }

    public function test_it_is_stopped_with_the_names_and_the_owner_can_do_it_all_the_same(): void
    {
        $this->shirtCosts();
        $this->discount(['percent' => 14])->assertSessionHasNoErrors(); // 17.20: 30.2%
        $answer = $this->discount(['percent' => 15]); // 17.00: 29.4%
        $answer->assertSessionHasErrors(['below_margin' => self::STOPS.'Example shirt. Change the discount, or tick “Sell below my lowest margin all the same”.']);
        $this->assertSame(1, ShopDiscount::query()->count());
        $this->get(route('admin.shop.discounts'))->assertOk()->assertSee('name="below_margin"', false);
        $this->discount(['percent' => 15, 'below_margin' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(2, ShopDiscount::query()->count());
        $this->assertSame([false, true], AuditLog::query()->where('event', 'shop.discount_added')->orderBy('id')->get()->map(fn (AuditLog $a) => $a->context['below_lowest_margin'])->all());
        $this->discount(['percent' => 16], ShopDiscount::query()->orderBy('id')->firstOrFail())->assertSessionHasErrors('below_margin');
        $this->assertSame(14, ShopDiscount::query()->orderBy('id')->firstOrFail()->percent);
        $this->flushSession();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.discounts'))->assertDontSee('Sell below my lowest margin');
    }

    public function test_nothing_is_stopped_where_a_number_is_missing_or_the_discount_sells_nothing(): void
    {
        $this->shirtCosts();
        $big = ['percent' => 90];
        foreach ([['active' => null], ['ends_at' => now()->subDay()->format('Y-m-d\TH:i')], ['kind' => 'delivery', 'percent' => null]] as $quiet) {
            $this->discount($quiet + $big)->assertSessionHasNoErrors();
        }
        Setting::put('shop.margin.lowest', null);
        $this->discount($big)->assertSessionHasNoErrors();
        Setting::put('shop.margin.products', [$this->shirt->id => 3000]);
        $this->discount($big)->assertSessionHasErrors('below_margin');
        Setting::put('shop.switch.margins', false);
        $this->discount($big)->assertSessionHasNoErrors();
        Setting::put('shop.switch.margins', true);
        \DB::table('purchase_lines')->update(['unit_minor' => null]);
        $this->discount($big)->assertSessionHasNoErrors();
    }

    public function test_an_amount_is_worked_out_for_the_fewest_pieces_it_counts_for(): void
    {
        $this->shirtCosts();
        $five = ['kind' => 'amount', 'percent' => null, 'amounts' => ['USD' => '5.00']];
        $this->discount($five)->assertSessionHasErrors('below_margin'); // 15.00 for one: 20%
        $this->discount(['minimum' => ['USD' => '40.00']] + $five)->assertSessionHasNoErrors(); // two for 35.00: 31.4%
        $this->discount(['minimum' => ['USD' => '20.00']] + $five)->assertSessionHasErrors('below_margin');
        $this->discount(['min_pieces' => 2] + $five)->assertSessionHasNoErrors();
        // Only in the currency we know the cost in. Nothing is converted.
        $this->discount(['amounts' => ['EUR' => '19.00']] + $five)->assertSessionHasNoErrors();
        $this->discount(['amounts' => ['USD' => '500.00']] + $five)->assertSessionHasErrors('below_margin');
    }

    public function test_buy_some_get_some_and_two_together(): void
    {
        $this->shirtCosts();
        $get = ['kind' => 'buy_get', 'percent' => null, 'get_pieces' => 1];
        $this->discount(['buy_pieces' => 2] + $get)->assertSessionHasErrors('below_margin'); // three for 40.00: 10%
        $this->discount(['buy_pieces' => 9] + $get)->assertSessionHasNoErrors(); // ten for 180.00: 33.3%
        $this->discount(['percent' => 8, 'stacks' => '1'])->assertSessionHasNoErrors();
        $this->discount(['percent' => 8])->assertSessionHasNoErrors();
        $this->discount(['percent' => 8, 'stacks' => '1'])->assertSessionHasErrors('below_margin'); // 16% together
        $this->discount(['percent' => 8, 'stacks' => '1', 'code' => 'EIGHT'])->assertSessionHasErrors('below_margin');
        ShopDiscount::query()->where('stacks', true)->get()->each->delete();
        $this->discount(['percent' => 8, 'stacks' => '1', 'code' => 'EIGHT'])->assertSessionHasNoErrors();
        $this->discount(['percent' => 8, 'stacks' => '1', 'code' => 'OTHER'])->assertSessionHasNoErrors(); // a cart takes one code
    }

    public function test_a_slightly_larger_cart_is_looked_at_too(): void
    {
        $this->shirtCosts();
        $get = ['kind' => 'buy_get', 'percent' => 40, 'buy_pieces' => 1, 'get_pieces' => 1];
        $this->discount($get)->assertSessionHasErrors('below_margin'); // two for 32.00: 25%
        $this->discount(['min_pieces' => 3] + $get)->assertSessionHasErrors('below_margin'); // four for 64.00: 25%
        $this->discount(['minimum' => ['USD' => '50.00']] + $get)->assertSessionHasErrors('below_margin');
        $this->discount(['min_pieces' => 3, 'percent' => 20] + $get)->assertSessionHasNoErrors(); // four for 72.00: 33.3%
    }

    public function test_two_offers_whose_groups_are_full_at_the_same_number_of_pieces(): void
    {
        $this->shirtCosts();
        Setting::put('shop.margin.lowest', 2200);
        $get = ['kind' => 'buy_get', 'percent' => 30, 'get_pieces' => 1, 'stacks' => '1'];
        $this->discount(['buy_pieces' => 1] + $get)->assertSessionHasNoErrors(); // two for 34.00: 29.4%
        // Three for 48.00 is 25% and four for 62.00 is 22.6%, but six cost only 90.00: 20%.
        $this->discount(['buy_pieces' => 2] + $get)->assertSessionHasErrors('below_margin');
    }

    public function test_only_some_of_the_others_count_for_a_small_cart(): void
    {
        $this->shirtCosts();
        $amount = ['kind' => 'amount', 'percent' => null, 'stacks' => '1'];
        $this->discount(['stacks' => '1'])->assertSessionHasNoErrors();
        $this->discount(['amounts' => ['USD' => '1.00'], 'minimum' => ['USD' => '200.00']] + $amount)->assertSessionHasNoErrors();
        $this->discount(['amounts' => ['USD' => '2.50']] + $amount)->assertSessionHasErrors('below_margin'); // one for 15.50: 22.6%
        // One for Nigeria and one for the rest of the world never count together.
        ShopDiscount::query()->get()->each->delete();
        $this->discount(['stacks' => '1', 'percent' => 12, 'zone' => ShopDiscount::HOME])->assertSessionHasNoErrors();
        $this->discount(['stacks' => '1', 'percent' => 12, 'zone' => ShopDiscount::ABROAD])->assertSessionHasNoErrors();
        $this->discount(['stacks' => '1', 'percent' => 2])->assertSessionHasNoErrors(); // 14% at most, never 26%
        $this->discount(['stacks' => '1', 'percent' => 4])->assertSessionHasErrors('below_margin');
    }

    public function test_only_products_it_is_about_are_named_and_a_long_list_is_cut(): void
    {
        Mail::fake();
        $this->shirtCosts();
        $shelf = ProductCollection::query()->create(['name' => 'Example shelf', 'slug' => 'example-shelf']);
        $cup = Product::query()->create(['name' => 'Example cup', 'slug' => 'example-cup', 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'published' => true, 'collection_id' => $shelf->id]);
        $this->discount(['percent' => 50, 'scope' => 'some', 'products' => [$cup->id]])->assertSessionHasNoErrors();
        $this->discount(['percent' => 50, 'scope' => 'collections', 'collections' => [$shelf->id]])->assertSessionHasNoErrors();
        $this->shirt->update(['collection_id' => $shelf->id]);
        $this->discount(['percent' => 50, 'scope' => 'collections', 'collections' => [$shelf->id]])->assertSessionHasErrors('below_margin');
        for ($n = 1; $n <= 12; $n++) {
            $one = Product::query()->create(['name' => sprintf('Another %02d', $n), 'slug' => 'another-'.$n, 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'USD', 'published' => true]);
            \DB::table('purchase_lines')->insert(['product_id' => $one->id, 'option' => '', 'unit_minor' => 900] + (array) \DB::table('purchase_lines')->select(['purchase_id', 'name', 'quantity'])->first());
        }
        $this->discount(['percent' => 50]);
        $this->assertStringContainsString('Another 01, Another 02', session('errors')->first('below_margin'));
        $this->assertStringContainsString(' and 3 more. ', session('errors')->first('below_margin'));
    }
}
