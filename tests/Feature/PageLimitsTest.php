<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Every page counts its own visits, and buyers who share one connection (a mobile network, an office) do not stop each other. */
class PageLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Product::query()->create(['name' => 'Mirror song', 'slug' => 'mirror-song', 'type' => 'music', 'price_minor' => 500, 'currency' => 'USD', 'published' => true]);
    }

    private function checkout(string $visitor = 'a'): TestResponse
    {
        // Every visitor has a session of their own.
        return $this->withCookie((string) config('session.cookie'), str_repeat($visitor, 40))->post('/cart/checkout');
    }

    public function test_searching_the_shop_does_not_stop_somebody_from_paying(): void
    {
        for ($typed = 0; $typed < 40; $typed++) {
            $this->get('/shop/suggest?q=mirror')->assertOk();
        }
        $this->assertNotSame(429, $this->checkout()->status());
        $this->assertNotSame(429, $this->post('/reader/verify', ['code' => '123456'])->status());
    }

    public function test_one_buyer_and_one_connection_have_limits_of_their_own(): void
    {
        for ($try = 1; $try <= 15; $try++) {
            $this->assertNotSame(429, $this->checkout('a')->status(), 'try '.$try);
        }
        $this->checkout('a')->assertStatus(429);
        // Somebody else on the same mobile network.
        foreach (['b', 'c', 'd'] as $visitor) {
            for ($try = 1; $try <= 14; $try++) {
                $this->assertNotSame(429, $this->checkout($visitor)->status(), $visitor.$try);
            }
        }
        // A program that takes a new session each time.
        $refused = 0;
        foreach (str_split('efghijklmnopqrstuvwxyz') as $visitor) {
            $refused += (int) ($this->checkout($visitor)->status() === 429);
        }
        $this->assertGreaterThan(0, $refused);
    }

    public function test_a_page_keeps_its_limit_and_pages_that_count_together_still_do(): void
    {
        for ($try = 1; $try <= 15; $try++) {
            $this->assertNotSame(429, $this->post('/reader/verify', ['code' => '123456'])->status());
        }
        $this->post('/reader/verify', ['code' => '123456'])->assertStatus(429);

        for ($try = 1; $try <= 15; $try++) {
            $this->assertNotSame(429, $this->post($try % 2 ? '/shop/withdraw' : '/shop/withdraw/confirm')->status());
        }
        $this->post('/shop/withdraw')->assertStatus(429);
        $this->post('/shop/withdraw/confirm')->assertStatus(429);
    }
}
