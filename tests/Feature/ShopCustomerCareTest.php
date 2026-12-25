<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopWish;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\ShopCheckout;
use App\Support\PageCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Wish lists, reviews by real buyers, what this browser looked at, and the owner's questions and answers. */
class ShopCustomerCareTest extends TestCase
{
    use RefreshDatabase;

    private Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
        $this->shirt = $this->product('Example shirt');
    }

    private function product(string $name, array $with = []): Product
    {
        return Product::query()->create($with + ['name' => $name, 'slug' => \Str::slug($name), 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'published' => true]);
    }

    private function hash(string $email = 'ada@example.com'): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }

    private function reader(string $email = 'ada@example.com'): static
    {
        return $this->withReader($this->hash($email));
    }

    private function bought(string $email = 'ada@example.com', ?Product $product = null): ShopOrder
    {
        $product ??= $this->shirt;
        $order = ShopOrder::query()->create(['uuid' => (string) \Str::uuid(), 'provider' => 'paystack', 'email' => $email, 'email_hash' => $this->hash($email), 'currency' => 'NGN',
            'items_minor' => 850000, 'amount_minor' => 850000]);
        $order->items()->create(['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'unit_minor' => 850000]);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    private function review(array $with = []): array
    {
        return $with + ['stars' => '4', 'name' => 'Ada', 'text' => 'Example review: it fits well.'];
    }

    private function schema(string $html): array
    {
        preg_match_all('~<script type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $found);

        return collect($found[1])->map(fn (string $json) => json_decode($json, true))->first(fn ($data) => ($data['@type'] ?? '') === 'Product' || isset($data['offers'])) ?? [];
    }

    public function test_a_signed_in_customer_keeps_a_wish_list_that_only_they_see(): void
    {
        $this->post('/reader/wishes', ['product' => $this->shirt->id])->assertRedirect(route('reader'));
        $this->assertSame(0, ShopWish::query()->count(), 'nothing without signing in');
        $this->get('/shop/example-shirt')->assertOk()->assertDontSee('Add to my wish list');
        $this->reader()->get('/shop/example-shirt')->assertSee('Add to my wish list');
        $this->reader()->post('/reader/wishes', ['product' => $this->shirt->id])->assertRedirect(route('shop.product', 'example-shirt'));
        $this->reader()->post('/reader/wishes', ['product' => $this->shirt->id]);
        $this->assertSame(1, ShopWish::query()->count(), 'a product is on the list once');
        $this->reader()->get('/shop/example-shirt')->assertSee('On your wish list');
        $this->reader()->get('/reader')->assertSee('My wish list')->assertSee('Example shirt');
        $this->reader('eve@example.com')->get('/reader')->assertDontSee('My wish list');
        $this->reader('eve@example.com')->delete('/reader/wishes/'.$this->shirt->id);
        $this->assertSame(1, ShopWish::query()->count());
        $this->reader()->delete('/reader/wishes/'.$this->shirt->id)->assertRedirect();
        $this->assertSame(0, ShopWish::query()->count());
    }

    public function test_a_wish_list_has_an_end_and_takes_only_what_is_in_the_shop(): void
    {
        $hidden = $this->product('Hidden thing', ['published' => false]);
        $this->reader()->post('/reader/wishes', ['product' => $hidden->id])->assertNotFound();
        for ($i = 0; $i < ShopWish::MOST; $i++) {
            ShopWish::query()->create(['email_hash' => $this->hash(), 'product_id' => $this->product('Thing '.$i)->id]);
        }
        $this->reader()->post('/reader/wishes', ['product' => $this->shirt->id])->assertSessionHasErrors('wish');
        $this->assertSame(ShopWish::MOST, ShopWish::query()->count());
    }

    public function test_only_a_buyer_can_write_a_review_and_it_waits_for_approval(): void
    {
        $this->post('/shop/example-shirt/review', $this->review())->assertRedirect(route('reader'));
        $this->reader()->get('/shop/example-shirt')->assertDontSee('Send my review');
        $this->reader()->post('/shop/example-shirt/review', $this->review())->assertForbidden();
        $this->bought('eve@example.com');
        $this->reader()->post('/shop/example-shirt/review', $this->review())->assertForbidden();
        $order = $this->bought();
        $this->reader()->get('/shop/example-shirt')->assertSee('Send my review');
        $this->reader()->post('/shop/example-shirt/review', $this->review(['stars' => '6']))->assertSessionHasErrors('stars');
        $this->reader()->post('/shop/example-shirt/review', $this->review(['text' => 'short']))->assertSessionHasErrors('text');
        $this->reader()->post('/shop/example-shirt/review', $this->review())->assertSessionHasNoErrors()->assertRedirect(route('shop.product', 'example-shirt').'#reviews');
        $review = ProductReview::query()->sole();
        $this->assertSame([ProductReview::WAITING, 4, $order->id, $this->hash()], [$review->status, $review->stars, $review->order_id, $review->email_hash]);
        $this->reader()->get('/shop/example-shirt')->assertSee('We read your review before it appears')->assertDontSee('Example review: it fits well.</p>', false);
        $this->flushSession()->get('/shop/example-shirt')->assertDontSee('it fits well');
    }

    public function test_a_refunded_or_unpaid_order_gives_no_review(): void
    {
        $order = $this->bought();
        app(ShopCheckout::class)->markRefunded($order, null);
        $this->reader()->post('/shop/example-shirt/review', $this->review())->assertForbidden();
    }

    public function test_no_stars_are_shown_or_told_to_google_without_approved_reviews(): void
    {
        $page = $this->get('/shop/example-shirt')->assertOk()->assertDontSee('out of 5')->assertDontSee('id="reviews"', false);
        $this->assertArrayNotHasKey('aggregateRating', $this->schema($page->getContent()));
        ProductReview::query()->create(['product_id' => $this->shirt->id, 'email_hash' => $this->hash(), 'name' => 'Ada', 'stars' => 1, 'text' => 'Example, not approved.']);
        app(\App\Services\ContentCache::class)->bump();
        $page = $this->get('/shop/example-shirt')->assertDontSee('out of 5');
        $this->assertArrayNotHasKey('aggregateRating', $this->schema($page->getContent()));
        $this->assertArrayNotHasKey('review', $this->schema($page->getContent()));
    }

    public function test_staff_approve_or_refuse_and_the_page_and_google_get_only_the_approved_ones(): void
    {
        foreach (['ada' => 5, 'eve' => 4, 'obi' => 1] as $who => $stars) {
            ProductReview::query()->create(['product_id' => $this->shirt->id, 'order_id' => $this->bought("$who@example.com")->id, 'email_hash' => $this->hash("$who@example.com"), 'name' => ucfirst($who), 'stars' => $stars, 'text' => "Example words of $who."]);
        }
        [$ada, $eve, $obi] = ProductReview::query()->orderBy('id')->get()->all();
        $this->signIn($this->staff(Role::ProductManager))->get('/admin/shop/reviews')->assertForbidden();
        $this->signIn($this->staff(Role::ProductManager))->put('/admin/shop/reviews/'.$ada->id, ['do' => 'approve', 'seen' => $ada->seen()])->assertForbidden();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get('/admin/shop/reviews')->assertOk()->assertSee('Example words of ada.')->assertDontSee('ada@example.com');
        $this->signIn($owner)->put('/admin/shop/reviews/'.$ada->id, ['do' => 'approve', 'seen' => $ada->seen()])->assertSessionHasNoErrors();
        $this->signIn($owner)->put('/admin/shop/reviews/'.$eve->id, ['do' => 'approve', 'seen' => $eve->seen()]);
        $this->signIn($owner)->put('/admin/shop/reviews/'.$obi->id, ['do' => 'refuse', 'seen' => $obi->seen()]);
        $this->assertSame([ProductReview::APPROVED, $owner->id], [$ada->refresh()->status, $ada->decided_by]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.review_refused']);
        auth()->logout();
        $page = $this->flushSession()->get('/shop/example-shirt')->assertSee('4.5 out of 5')->assertSee('Example words of ada.')->assertSee('Example words of eve.')->assertDontSee('Example words of obi.')->assertSee('Bought here');
        $data = $this->schema($page->getContent());
        $this->assertEquals(['@type' => 'AggregateRating', 'ratingValue' => 4.5, 'reviewCount' => 2, 'bestRating' => 5, 'worstRating' => 1], $data['aggregateRating']);
        $this->assertSame(['Eve', 'Ada'], array_column(array_column($data['review'], 'author'), 'name'));
        // Taking an approval back removes it everywhere.
        $this->signIn($owner)->put('/admin/shop/reviews/'.$eve->id, ['do' => 'refuse', 'seen' => $eve->seen()]);
        auth()->logout();
        $this->flushSession()->get('/shop/example-shirt')->assertDontSee('Example words of eve.')->assertSee('5 out of 5');
    }

    public function test_a_buyer_can_change_or_delete_their_review_and_a_change_waits_again(): void
    {
        $this->bought();
        $this->reader()->post('/shop/example-shirt/review', $this->review());
        ProductReview::query()->sole()->update(['status' => ProductReview::APPROVED]);
        $this->reader()->post('/shop/example-shirt/review', $this->review(['text' => 'Example review, changed later.']));
        $this->assertSame([ProductReview::WAITING, 'Example review, changed later.'], [ProductReview::query()->sole()->status, ProductReview::query()->sole()->text]);
        $this->reader('eve@example.com')->delete('/shop/example-shirt/review');
        $this->assertSame(1, ProductReview::query()->count());
        $this->reader()->delete('/shop/example-shirt/review')->assertRedirect();
        $this->assertSame(0, ProductReview::query()->count());
    }

    public function test_what_was_looked_at_stays_in_this_browser_and_works_with_ready_made_pages(): void
    {
        config(['site.page_cache' => true]);
        $mug = $this->product('Example mug');
        $this->get('/shop/example-shirt')->assertOk();
        $this->get('/shop/example-mug')->assertOk();
        $second = $this->get('/shop/example-shirt')->assertOk();
        $this->assertSame('hit', $second->headers->get('X-Page-Cache'));
        $second->assertDontSee('You looked at');
        $this->get('/cart')->assertOk()->assertSee('You looked at')->assertSeeInOrder(['Example shirt', 'Example mug']);
        $mug->update(['published' => false]);
        $this->get('/cart')->assertDontSee('<h3><a href="'.$mug->url(), false);
        $this->post('/shop/looked/forget')->assertRedirect(route('shop.cart'));
        $this->get('/cart')->assertDontSee('You looked at');
        $this->get('/shop/nothing-here')->assertNotFound();
        $this->get('/cart')->assertDontSee('You looked at');
        $this->get('/shop/example-shirt');
        $this->flushSession()->get('/cart')->assertDontSee('You looked at');
        Setting::put('shop.switch.looked', false);
        $this->get('/shop/example-shirt');
        $this->get('/cart')->assertDontSee('You looked at');
    }

    public function test_the_owner_writes_questions_and_answers(): void
    {
        $this->get('/shop/example-shirt')->assertDontSee('Questions and answers');
        $this->signIn($this->staff(Role::CustomerSupport))->get('/admin/shop/questions')->assertForbidden();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/shop/questions', ['product_id' => $this->shirt->id, 'question' => 'Example question?', 'answer' => 'Example <b>answer</b>.'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post('/admin/shop/questions', ['product_id' => '', 'question' => 'Example for the whole shop?', 'answer' => 'Example yes.']);
        $this->signIn($owner)->post('/admin/shop/questions', ['question' => '', 'answer' => ''])->assertSessionHasErrors(['question', 'answer']);
        $this->signIn($owner)->get('/admin/shop/questions')->assertOk()->assertSee('Example for the whole shop?');
        auth()->logout();
        $this->flushSession()->get('/shop/example-shirt')->assertSee('Questions and answers')->assertSee('Example question?')->assertSee('Example &lt;b&gt;answer&lt;/b&gt;.', false)->assertDontSee('whole shop?');
        $this->get('/shop')->assertSee('Example for the whole shop?')->assertDontSee('Example question?');
        $one = ProductQuestion::query()->orderBy('id')->first();
        $this->signIn($owner)->put('/admin/shop/questions/'.$one->id, ['product_id' => $this->shirt->id, 'question' => 'Changed question?', 'answer' => 'Example.'])->assertSessionHasNoErrors();
        $this->signIn($owner)->delete('/admin/shop/questions/'.$one->id);
        $this->assertSame(1, ProductQuestion::query()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.question_deleted']);
    }

    public function test_the_account_file_has_them_and_deleting_the_account_removes_them(): void
    {
        $this->bought();
        $this->reader()->post('/reader/wishes', ['product' => $this->shirt->id]);
        $this->reader()->post('/shop/example-shirt/review', $this->review());
        $data = $this->reader()->get('/reader/data')->json();
        $this->assertSame(['Example shirt', 'Example review: it fits well.'], [$data['wish_list'][0]['name'], $data['reviews'][0]['text']]);
        $this->reader()->delete('/reader', ['sure' => '1']);
        $this->assertSame([0, 0], [ShopWish::query()->count(), ProductReview::query()->count()]);
    }

    public function test_each_part_can_be_switched_off_and_the_privacy_page_follows(): void
    {
        ProductReview::query()->create(['product_id' => $this->shirt->id, 'email_hash' => $this->hash(), 'name' => 'Ada', 'stars' => 5, 'text' => 'Example words.', 'status' => ProductReview::APPROVED]);
        $this->bought();
        $this->get('/privacy')->assertSee('If you write a review')->assertSee('wish list');
        foreach (['wishes', 'reviews', 'questions'] as $switch) {
            Setting::put('shop.switch.'.$switch, false);
        }
        // A review is still stored, so its sentence stays; nobody has a wish list.
        $this->get('/privacy')->assertSee('If you write a review')->assertDontSee('wish list');
        $this->reader()->get('/shop/example-shirt')->assertOk()->assertDontSee('Example words.')->assertDontSee('wish list')->assertDontSee('Send my review');
        $this->reader()->post('/shop/example-shirt/review', $this->review())->assertNotFound();
        $this->reader()->post('/reader/wishes', ['product' => $this->shirt->id])->assertNotFound();
    }

    public function test_the_shop_works_before_its_new_tables_are_there(): void
    {
        foreach (['shop_wishes', 'product_reviews', 'product_questions'] as $table) {
            \Illuminate\Support\Facades\Schema::drop($table);
        }
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->get('/shop')->assertOk();
        $this->get('/shop/example-shirt')->assertOk();
        $this->reader()->get('/shop/example-shirt')->assertOk();
        $this->reader()->get('/reader')->assertOk();
        $this->reader()->get('/reader/data')->assertOk();
        $this->reader()->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->get('/privacy')->assertOk();
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
    }
}
