<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\ShopOrder;
use App\Support\AddressFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce milestone 17: addresses and phone numbers as the buyer's country writes them. */
class ShopAddressTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    private function pay(array $with): \Illuminate\Testing\TestResponse
    {
        return $this->post('/cart/checkout', $with + ['name' => 'Ada Obi', 'country' => 'DE', 'street' => '1 Example Street', 'city' => 'Example', 'postcode' => '10115', 'phone' => '+49 30 000000', 'email' => 'ada@example.com', 'currency' => 'NGN', 'choices' => '1']);
    }

    private function cart(): void
    {
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
        $shirt = $this->shirt(['other_prices' => ['NGN' => 1500000]]);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1])->assertSessionHasNoErrors();
    }

    public function test_a_postcode_is_asked_for_and_checked_only_where_the_rule_is_sure(): void
    {
        $this->cart();
        $this->pay(['postcode' => ''])->assertSessionHasErrors('postcode');
        $this->pay(['postcode' => '1011'])->assertSessionHasErrors(['postcode' => 'This postcode does not fit the country you chose. There it looks like 10115.']);
        $this->pay(['country' => 'US', 'postcode' => '10001', 'region' => ''])->assertSessionHasErrors('region');
        $this->assertSame(0, ShopOrder::query()->count());
        $this->pay(['country' => 'GB', 'postcode' => 'sw1a 1aa'])->assertSessionHasNoErrors();
        $this->pay(['country' => 'GH', 'postcode' => ''])->assertSessionHasNoErrors();
        $this->pay(['country' => 'NG', 'postcode' => ''])->assertSessionHasNoErrors();
        $this->assertSame(3, ShopOrder::query()->count());
    }

    public function test_a_phone_number_can_be_written_as_people_write_it(): void
    {
        $this->cart();
        foreach (['call me', '123', '+234 800 abc', '1234567890123456'] as $wrong) {
            $this->pay(['phone' => $wrong])->assertSessionHasErrors('phone');
        }
        foreach (['+234 800', '(030) 123-456', '0803.000.0000', '030/123456'] as $right) {
            $this->pay(['phone' => $right])->assertSessionHasNoErrors();
        }
    }

    public function test_an_address_is_printed_in_the_order_of_its_country(): void
    {
        $at = ['street' => '1 Example Street', 'city' => 'Town', 'region' => 'State', 'postcode' => '12345'];
        $this->assertSame(['1 Example Street', '12345 Town', 'State', 'Germany'], AddressFormat::lines($at + ['country' => 'DE']));
        $this->assertSame(['1 Example Street', 'Town, State 12345', 'United States'], AddressFormat::lines($at + ['country' => 'US']));
        $this->assertSame(['1 Example Street', 'Town', 'State', '12345', 'United Kingdom'], AddressFormat::lines($at + ['country' => 'GB']));
        $this->assertSame(['1 Example Street', 'Town 12345', 'State', 'Nigeria'], AddressFormat::lines($at + ['country' => 'NG']));
        $this->assertSame(['1 Example Street', '12345 Town', 'State', 'Ghana'], AddressFormat::lines($at + ['country' => 'GH']), 'as before where no rule is written down');
        $this->assertSame(['Town'], AddressFormat::lines(['city' => 'Town', 'country' => 'US'], false));
    }

    public function test_the_form_says_what_the_country_needs(): void
    {
        $this->cart();
        $this->get('/cart')->assertOk()->assertSee('data-address=', false)->assertSee('(optional)');
        $this->pay(['postcode' => ''])->assertSessionHasErrors('postcode');
        $page = (string) $this->get('/cart')->getContent();
        $this->assertMatchesRegularExpression('/id="co-postcode"[^>]*placeholder="10115"[^>]*required/', $page);
    }
}
