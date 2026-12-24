<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** One search box for the office. It never shows anybody something they could not open. */
class OfficeSearchTest extends TestCase
{
    use RefreshDatabase;

    private ShopOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->order = ShopOrder::query()->forceCreate(['uuid' => '3bf44d7e-0000-4000-8000-000000000000', 'provider' => 'paystack', 'email' => 'ada@example.com', 'email_hash' => app(CommentGuard::class)->emailHash('ada@example.com'),
            'currency' => 'NGN', 'items_minor' => 1, 'amount_minor' => 1, 'status' => ShopOrder::PAID, 'paid_at' => now()]);
        Product::query()->create(['name' => 'Harmattan shirt', 'slug' => 'harmattan', 'type' => 'clothing', 'price_minor' => 1, 'currency' => 'NGN', 'sku' => 'TNM-077']);
    }

    private function find(string $q, Role|string|User $who = Role::Owner): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($who instanceof User ? $who : $this->staff($who))->get(route('admin.search', ['q' => $q]));
    }

    public function test_orders_products_and_stories_are_found_from_one_box(): void
    {
        $this->article($this->staff(Role::Editor), null, ['title' => 'Harmattan arrives early']);
        $this->find('harmattan')->assertOk()->assertSee('Harmattan shirt')->assertSee('Harmattan arrives early');
        $this->find('tnm-077')->assertSee('Harmattan shirt');
        $this->find('3BF44D7E')->assertSee(route('admin.shop.order', $this->order), false);
        $this->find('ada@example.com')->assertSee('3BF44D7E');
        $this->find('%')->assertDontSee('Harmattan shirt');
        $this->find('')->assertOk()->assertDontSee('Nothing found');
        $this->find('zzzz')->assertSee('Nothing found');
    }

    public function test_each_person_finds_only_what_they_may_open(): void
    {
        $this->article($this->staff(Role::Editor), null, ['title' => 'Harmattan arrives early']);
        $this->find('harmattan', Role::from('product_manager'))->assertOk()->assertSee('Harmattan shirt')->assertDontSee('Harmattan arrives early');
        $this->find('harmattan', Role::from('warehouse_manager'))->assertDontSee('Harmattan shirt');
        $this->find('3bf44d7e', Role::from('product_manager'))->assertDontSee('3BF44D7E')->assertSee('Nothing found');
        $this->find('ada@example.com', Role::from('auditor'))->assertDontSee('3BF44D7E');
        $this->find('harmattan', Role::from('editor'))->assertSee('Harmattan arrives early')->assertDontSee('Harmattan shirt');
        // A writer finds their own stories, not somebody else's.
        $this->find('harmattan', Role::Author)->assertDontSee('Harmattan arrives early');
    }

    public function test_a_reader_cannot_search(): void
    {
        $this->find('harmattan', Role::Reader)->assertForbidden();
    }
}
