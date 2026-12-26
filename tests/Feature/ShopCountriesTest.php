<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\Legal\CountryCheck;
use App\Support\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 17: what is missing before the owner sells to a country, and countries that are closed. */
class ShopCountriesTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    private function sells(): void
    {
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
    }

    private function guest(): static
    {
        auth()->logout();
        $this->flushSession();

        return $this;
    }

    public function test_the_page_lists_what_is_missing_and_never_says_that_selling_is_allowed(): void
    {
        $this->sells();
        $this->shirt(['other_prices' => ['NGN' => 1500000]]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.countries'))->assertOk()
            ->assertSee('The site cannot know whether you may sell somewhere')->assertSee('LUCID')->assertSee('Your terms of sale')->assertSee('tax adviser')->assertSee('Fibres, maker or safety information of one product');
        $this->get(route('admin.shop'))->assertSee('People can order although something is missing');
        $of = fn (string $market) => implode(' ', array_column(app(CountryCheck::class)->all()[$market]['missing'], 0));
        $this->assertStringNotContainsString('LUCID', $of('EU'));
        $this->assertStringNotContainsString('customs', $of('NG'));
        $this->assertStringContainsString('customs', $of('US'));

        $save = fn (array $with, string $market = 'DE') => $this->put(route('admin.shop.countries.facts', $market), $with + ['market' => $market]);
        $save(['tax' => 'Example adviser'])->assertSessionHasErrors('tax_on');
        $save(['tax' => 'Example adviser', 'tax_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('tax_on');
        $save(['tax' => 'Example adviser', 'tax_on' => now()->toDateString(), 'packaging' => 'DE0000000000000'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('tax adviser', $of('DE'));
        $this->assertStringNotContainsString('LUCID', $of('DE'));
        $this->assertStringContainsString('lawyer', $of('DE'));
        $this->assertStringContainsString('tax adviser', $of('EU'), 'one country says nothing about the others');
    }

    public function test_nobody_can_order_from_a_closed_country(): void
    {
        $this->sells();
        $shirt = $this->shirt(['other_prices' => ['NGN' => 1500000]]);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.countries.market', 'DE'), ['open' => '0'])->assertSessionHasNoErrors();
        $this->put(route('admin.shop.countries.update'), ['countries' => 'Atlantis'])->assertSessionHasErrors('countries');
        $this->assertSame(['DE'], Shop::closed());
        $this->put(route('admin.shop.countries.update'), ['countries' => 'Germany, Ghana'])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('GH', Shop::countries());
        $this->assertArrayHasKey('FR', Shop::countries());
        $this->guest()->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1])->assertSessionHasNoErrors();
        // The address of the bill may be anywhere; only the parcel cannot go there.
        $this->assertSame(1, preg_match('/<select id="co-country".*?<\/select>/s', (string) $this->get('/cart')->getContent(), $list));
        $this->assertStringNotContainsString('value="DE"', $list[0]);
        $this->assertStringContainsString('value="FR"', $list[0]);
        $to = fn (string $country, string $postcode = '') => $this->post('/cart/checkout', ['name' => 'Ada Obi', 'country' => $country, 'street' => '1 Example Street', 'city' => 'Example', 'postcode' => $postcode, 'phone' => '+234 800', 'email' => 'ada@example.com', 'currency' => 'NGN', 'choices' => '1']);
        $to('DE', '10115')->assertSessionHasErrors('country');
        $to('GH')->assertSessionHasErrors('country');
        $this->assertSame(0, ShopOrder::query()->count());
        $to('KE')->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.countries.market', 'DE'), ['open' => '1'])->assertSessionHasNoErrors();
        $this->assertArrayHasKey('DE', Shop::countries());
        $this->assertSame(['GH'], Shop::closed());
    }

    public function test_only_people_who_change_the_shop_settings_open_this_page(): void
    {
        foreach ([Role::StoreManager, Role::ProductManager, Role::Author] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.shop.countries'))->assertForbidden();
            $this->put(route('admin.shop.countries.update'), ['countries' => 'Germany'])->assertForbidden();
            $this->post(route('admin.shop.countries.market', 'DE'), ['open' => '0'])->assertForbidden();
            $this->put(route('admin.shop.countries.facts', 'DE'), [])->assertForbidden();
        }
        $this->assertSame([], Shop::closed());
    }
}
