<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopFileNews;
use App\Models\Product;
use App\Models\ProductFileRule;
use App\Models\ProductVersion;
use App\Models\Setting;
use App\Models\ShopFileDownload;
use App\Models\ShopFileRight;
use App\Models\ShopOrder;
use App\Services\Shop\Files\FileRights;
use App\Services\Shop\Files\Versions;
use App\Services\Shop\ProductFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakePaystackShop;
use Tests\Support\ReadsPhrases;
use Tests\TestCase;

/** Songs and files: how often and how long, versions, licence, preview, and access that ends. SIMULATION: Paystack is pretended. */
class ShopFilesTest extends TestCase
{
    use FakePaystackShop, ReadsPhrases, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
    }

    private function get1(ShopOrder $order): TestResponse
    {
        return $this->get("/shop/download/{$order->uuid}/{$order->items()->sole()->id}");
    }

    /** @param  array<string, mixed>  $with */
    private function rule(Product $product, array $with): void
    {
        ProductFileRule::query()->updateOrCreate(['product_id' => $product->id], $with);
    }

    private function upload(string $name, string $content): string
    {
        $token = (string) Str::uuid();
        Storage::disk('local')->put("shop-files/$token/$name", $content);
        Cache::put('shop-file:'.auth()->id().':'.$token, ['file_path' => "shop-files/$token/$name", 'file_name' => $name, 'file_size' => strlen($content)], 600);

        return $token;
    }

    public function test_without_a_rule_a_buyer_downloads_as_often_as_before(): void
    {
        $order = $this->paidOrder();
        for ($i = 0; $i < 3; $i++) {
            $this->travel(2)->hours();
            $this->get1($order)->assertOk()->assertDownload('song.mp3');
        }
        $this->assertSame(3, ShopFileDownload::query()->count());
        $this->get('/shop/order/'.$order->uuid)->assertSee('Download <span translate="no">Mirror song</span>', false)->assertDontSee('downloads left');
    }

    public function test_the_limit_counts_whole_downloads_and_not_a_broken_one_that_goes_on(): void
    {
        $this->rule($this->song(), ['most' => 2]);
        $this->get('/shop/mirror-song')->assertSee('You can download it 2 times.');
        $order = $this->paidOrder();
        $this->get1($order)->assertOk();
        $this->get1($order)->assertOk();
        $this->assertSame(1, ShopFileDownload::query()->count(), 'the same download within half an hour');
        $this->get('/shop/order/'.$order->uuid)->assertSee('1 of 2 downloads left');
        $this->travel(1)->hours();
        $this->get1($order)->assertOk();
        $this->get1($order)->assertOk();
        $this->travel(1)->hours();
        $this->get1($order)->assertRedirect('/shop/order/'.$order->uuid);
        $this->get('/shop/order/'.$order->uuid)->assertSee('You used all 2 downloads')->assertDontSee('Download <span translate="no">Mirror song</span>', false);
        $this->assertSame(2, ShopFileDownload::query()->count());
    }

    public function test_a_change_of_the_rule_never_takes_anything_from_people_who_bought_before(): void
    {
        $this->rule($song = $this->song(), ['most' => 5, 'days' => 30, 'licence' => 'Example licence A']);
        $order = $this->paidOrder();
        $this->rule($song, ['most' => 1, 'days' => 1, 'licence' => 'Example licence B']);
        $this->travel(29)->days();
        $this->get1($order)->assertOk();
        $this->get('/shop/order/'.$order->uuid)->assertSee('4 of 5 downloads left')->assertSee('Example licence A')->assertDontSee('Example licence B');
        $this->travel(2)->days();
        $this->get1($order)->assertRedirect('/shop/order/'.$order->uuid);
        $this->get('/shop/order/'.$order->uuid)->assertSee('The time to download it is over');
    }

    public function test_a_link_for_another_device_ends_and_does_not_open_the_order(): void
    {
        $order = $this->paidOrder();
        $at = "/shop/order/{$order->uuid}/files/{$order->items()->sole()->id}/link";
        $this->post($at)->assertRedirect('/shop/order/'.$order->uuid);
        $link = session('file_link')['url'];
        $this->assertStringNotContainsString($order->uuid, $link);
        $this->get('/shop/order/'.$order->uuid)->assertSee('This link works until');
        $this->flushSession();
        $this->get($link)->assertOk()->assertDownload('song.mp3')->assertHeader('X-Robots-Tag');
        $this->get(str_replace('signature=', 'signature=0', $link))->assertForbidden();
        $this->travel(25)->hours();
        $this->get($link)->assertForbidden();
    }

    public function test_nobody_gets_a_file_of_an_order_that_is_not_paid_or_of_another_order(): void
    {
        $paid = $this->paidOrder();
        $other = $this->buys(null, 'eve@example.com');
        $item = $paid->items()->sole()->id;
        $this->get("/shop/download/{$other->uuid}/{$item}")->assertNotFound();
        $this->post("/shop/order/{$other->uuid}/files/{$item}/link")->assertNotFound();
        $this->post("/shop/order/{$other->uuid}/files/{$other->items()->sole()->id}/link")->assertNotFound();
        $right = app(FileRights::class)->right($other->items()->sole());
        $this->get(url()->temporarySignedRoute('shop.file', now()->addHour(), ['right' => $right->uuid]))->assertNotFound();
    }

    public function test_the_file_is_gone_after_a_whole_refund_and_after_a_return_that_paid_for_it(): void
    {
        $order = $this->paidOrder();
        $right = app(FileRights::class)->right($order->items()->sole());
        $link = url()->temporarySignedRoute('shop.file', now()->addHour(), ['right' => $right->uuid]);
        $order->update(['status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
        $this->get1($order)->assertNotFound();
        $this->get($link)->assertNotFound();

        // A shirt and a song: only the song's money went back, so the order stays paid.
        $order->update(['status' => ShopOrder::PAID, 'refunded_at' => null]);
        $this->get1($order)->assertOk();
        $refund = (string) Str::uuid();
        $return = DB::table('shop_returns')->insertGetId(['uuid' => (string) Str::uuid(), 'form' => (string) Str::uuid(), 'number' => 'R-EXAMPL', 'order_id' => $order->id, 'kind' => 'return', 'reason' => 'mind', 'wish' => 'money', 'status' => 'done', 'refund_key' => $refund, 'refund_minor' => 300000, 'value_minor' => 300000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('shop_return_items')->insert(['return_id' => $return, 'order_item_id' => $order->items()->sole()->id, 'quantity' => 1]);
        $this->get1($order)->assertOk();
        DB::table('shop_refunds')->insert(['uuid' => $refund, 'order_id' => $order->id, 'attempt_id' => $order->attempts()->value('id'), 'amount_minor' => 300000, 'currency' => 'NGN', 'state' => 'done', 'done_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->get1($order)->assertRedirect('/shop/order/'.$order->uuid);
        $this->get('/shop/order/'.$order->uuid)->assertSee('You got your money back for this file')->assertDontSee('Download <span translate="no">Mirror song</span>', false);
    }

    /**
     * A file for 3000 and a shirt for 1000, with 1000 off by a discount or points and 500 for delivery: 3500 paid, so the file cost 2250.
     *
     * @return array{0: ShopOrder, 1: \App\Models\ShopOrderItem, 2: \App\Models\ShopOrderItem}
     */
    private function mixedOrder(int $off = 1000): array
    {
        $song = $this->song();
        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000, 'currency' => 'NGN', 'options' => ['M' => 10], 'published' => true]);
        $order = ShopOrder::query()->forceCreate(['uuid' => (string) Str::uuid(), 'provider' => 'paystack', 'email_hash' => str_repeat('a', 64), 'email' => 'ada@example.com', 'currency' => 'NGN', 'items_minor' => 4000, 'discount_minor' => $off, 'delivery_minor' => 500, 'amount_minor' => 4500 - $off, 'needs_delivery' => true]);
        $file = $order->items()->create(['product_id' => $song->id, 'name' => $song->name, 'quantity' => 1, 'unit_minor' => 3000]);
        $cloth = $order->items()->create(['product_id' => $shirt->id, 'name' => $shirt->name, 'option' => 'M', 'quantity' => 1, 'unit_minor' => 1000]);
        app(\App\Services\Shop\ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return [$order->refresh(), $file, $cloth];
    }

    /** @param  list<\App\Models\ShopOrderItem>  $lines */
    private function givenBack(ShopOrder $order, array $lines, int $minor, int $extras = 0, string $state = 'done', array $with = []): \App\Models\ShopReturn
    {
        $return = \App\Models\ShopReturn::query()->create($with + ['uuid' => (string) Str::uuid(), 'form' => (string) Str::uuid(), 'number' => \App\Models\ShopReturn::freeNumber(), 'order_id' => $order->id, 'money_order_id' => $order->id, 'kind' => 'return', 'reason' => 'mind', 'wish' => 'money',
            'status' => 'done', 'refund_key' => $this->refund($order, $minor, $state), 'refund_minor' => $minor, 'extras_minor' => $extras, 'value_minor' => array_sum(array_map(fn ($line) => $line->unit_minor, $lines)), 'closed_at' => now()]);
        foreach ($lines as $line) {
            $return->items()->create(['order_item_id' => $line->id, 'quantity' => 1]);
        }

        return $return;
    }

    private function refund(ShopOrder $order, int $minor, string $state = 'done'): string
    {
        $key = (string) Str::uuid();
        DB::table('shop_refunds')->insert(['uuid' => $key, 'order_id' => $order->id, 'attempt_id' => $order->attempts()->value('id'), 'amount_minor' => $minor, 'currency' => 'NGN', 'state' => $state, 'done_at' => $state === 'done' ? now() : null, 'created_at' => now(), 'updated_at' => now()]);

        return $key;
    }

    private function isOpenFor(ShopOrder $order, \App\Models\ShopOrderItem $item): bool
    {
        return app(FileRights::class)->of($order->refresh(), $item->refresh())?->isOpen() === true;
    }

    public function test_all_that_was_really_paid_for_a_file_closes_it_also_when_a_discount_paid_a_part(): void
    {
        [$order, $file] = $this->mixedOrder();
        $this->assertTrue($this->isOpenFor($order, $file));
        $this->givenBack($order, [$file], 2250);
        $this->assertFalse($this->isOpenFor($order, $file), '2250 is all they paid for it');
        $this->get("/shop/download/{$order->uuid}/{$file->id}")->assertRedirect('/shop/order/'.$order->uuid);
    }

    public function test_delivery_in_a_refund_never_counts_as_money_for_the_file(): void
    {
        // 4000 went back, as much as both pieces cost, but 500 of it is the delivery.
        [$order, $file, $shirt] = $this->mixedOrder(0);
        $this->givenBack($order, [$file, $shirt], 4000, 500);
        $this->assertTrue($this->isOpenFor($order, $file), '500 for the pieces is still missing');
    }

    public function test_a_refund_of_the_shirt_leaves_the_file_open(): void
    {
        [$order, $file, $shirt] = $this->mixedOrder();
        $this->givenBack($order, [$shirt], 750);
        $this->assertTrue($this->isOpenFor($order, $file));
    }

    public function test_a_file_stays_open_until_the_refund_is_finished_and_earlier_refunds_count(): void
    {
        [$order, $file] = $this->mixedOrder();
        $return = $this->givenBack($order, [$file], 2250, 0, 'sent');
        $this->assertTrue($this->isOpenFor($order, $file), 'the money is still on its way');
        DB::table('shop_refunds')->where('uuid', $return->refund_key)->update(['state' => 'failed']);
        $this->assertTrue($this->isOpenFor($order, $file), 'it did not go');
        DB::table('shop_refunds')->delete();
        // 1000 went back first and 1250 later.
        $return->update(['earlier_refunds' => [['key' => $this->refund($order, 1000), 'minor' => 1000, 'extras' => 0]], 'refund_key' => $this->refund($order, 1000), 'refund_minor' => 1000]);
        $this->assertTrue($this->isOpenFor($order, $file), '250 is missing');
        DB::table('shop_refunds')->where('uuid', $return->refund_key)->update(['amount_minor' => 1250]);
        $return->update(['refund_minor' => 1250]);
        $this->assertFalse($this->isOpenFor($order, $file));
        DB::table('shop_refunds')->delete();
        // All of it went back, and then they withdrew: the money stays given back while somebody looks at the withdrawal.
        $return->update(['earlier_refunds' => [['key' => $this->refund($order, 2250), 'minor' => 2250, 'extras' => 0]], 'refund_key' => null, 'refund_minor' => null, 'status' => 'approved', 'closed_at' => null]);
        $this->assertFalse($this->isOpenFor($order, $file));
    }

    public function test_a_return_without_any_refund_never_closes_a_file_that_cost_nothing(): void
    {
        [$order, $file] = $this->mixedOrder(4000);
        $this->givenBack($order, [$file], 0, 0, 'done', ['refund_key' => null, 'refund_minor' => null, 'status' => 'asked', 'closed_at' => null]);
        $this->assertTrue($this->isOpenFor($order, $file));
    }

    public function test_only_a_real_continuation_goes_on_without_counting(): void
    {
        $this->rule($this->song(), ['most' => 1]);
        $order = $this->paidOrder();
        $item = $order->items()->sole();
        $at = "/shop/download/{$order->uuid}/{$item->id}";
        $this->get($at)->assertOk();
        $this->travel(2)->hours();
        $this->get($at, ['Range' => 'bytes=2-'])->assertStatus(206);
        $this->assertSame(1, ShopFileDownload::query()->count(), 'the rest of a download that broke off');
        // Each of these would give the whole file, so it is a new download, and none is left.
        foreach ([['Range' => 'bytes=1-,0-'], ['Range' => 'bytes=2-', 'If-Range' => '"other"'], ['Range' => 'bytes=0-'], ['Range' => 'bytes=1-x']] as $headers) {
            $this->get($at, $headers)->assertRedirect('/shop/order/'.$order->uuid);
        }
    }

    public function test_a_download_goes_on_only_so_many_times_before_it_counts_again(): void
    {
        $this->rule($this->song(), ['most' => 2]);
        $order = $this->paidOrder();
        $at = "/shop/download/{$order->uuid}/{$order->items()->sole()->id}";
        $this->get($at)->assertOk();
        for ($i = 0; $i < FileRights::GOES_ON; $i++) {
            $this->get($at, ['Range' => 'bytes=1-'])->assertStatus(206);
        }
        $this->assertSame(1, ShopFileDownload::query()->count());
        $this->get($at, ['Range' => 'bytes=1-'])->assertStatus(206);
        $this->assertSame(2, ShopFileDownload::query()->count());
        for ($i = 0; $i < FileRights::GOES_ON; $i++) {
            $this->get($at)->assertOk();
        }
        $this->get($at)->assertRedirect('/shop/order/'.$order->uuid);
        $this->get($at, ['Range' => 'bytes=1-'])->assertRedirect('/shop/order/'.$order->uuid);
    }

    public function test_a_file_people_pay_for_never_becomes_the_public_preview_or_the_other_way_round(): void
    {
        $song = $this->song(['name' => 'Example book', 'type' => 'digital', 'file_name' => 'book.pdf']);
        $this->signIn($this->staff(Role::ProductManager));
        $at = "/admin/shop/{$song->id}/files";
        // An earlier version is not for everyone either: some people have only that one.
        $this->post($at, ['file_token' => $this->upload('two.pdf', 'SECOND')])->assertSessionHasNoErrors();
        $this->put($at, ['updates' => 1, 'preview_token' => $this->upload('pages.pdf', 'MUSIC')])->assertSessionHasErrors('preview_token');
        $this->put($at, ['updates' => 1, 'preview_token' => $pages = $this->upload('pages.pdf', 'PAGES')])->assertSessionHasNoErrors();
        // The preview as the file that is sold: as a new version, and in the form of the product.
        $this->post($at, ['file_token' => $pages])->assertSessionHasErrors('file_token');
        $this->post($at, ['file_token' => $this->upload('three.pdf', 'PAGES')])->assertSessionHasErrors('file_token');
        $form = ['name' => 'Example book', 'type' => 'digital', 'prices' => ['NGN' => '3000'], 'published' => '1'];
        $this->put(route('admin.shop.update', $song), $form + ['file_token' => $this->upload('four.pdf', 'PAGES')])->assertSessionHasErrors('file_token');
        $this->assertSame('SECOND', Storage::disk('local')->get($song->refresh()->file_path));
        // An earlier version that is the preview now, from before this was checked.
        $first = ProductVersion::query()->where('product_id', $song->id)->where('number', 1)->sole();
        Storage::disk('local')->put($first->file_path, 'PAGES');
        $this->put("{$at}/{$first->id}")->assertSessionHasErrors('version');
        $this->assertSame('SECOND', Storage::disk('local')->get($song->refresh()->file_path));
        // The file of another product, by an upload that was used there.
        $this->post(route('admin.shop.store'), ['name' => 'Other book', 'file_token' => $other = $this->upload('other.pdf', 'OTHER')] + $form)->assertSessionHasNoErrors();
        $this->put($at, ['updates' => 1, 'preview_token' => $other])->assertSessionHasErrors('preview_token');
    }

    public function test_what_is_public_for_one_product_is_never_sold_as_another_and_the_other_way_round(): void
    {
        $this->signIn($this->staff(Role::ProductManager));
        $form = ['type' => 'music', 'prices' => ['NGN' => '3000'], 'published' => '1'];
        $sample = $this->upload('sample.mp3', 'SAMPLE');
        $this->post(route('admin.shop.store'), $form + ['name' => 'Song A', 'file_token' => $song = $this->upload('a.mp3', 'SONG A'), 'sample_token' => $sample])->assertSessionHasNoErrors();
        $a = Product::query()->where('name', 'Song A')->sole();
        // The same upload, and the same content uploaded again, as the file of product B.
        foreach ([$sample, $this->upload('again.mp3', 'SAMPLE')] as $token) {
            $this->post(route('admin.shop.store'), $form + ['name' => 'Song B', 'file_token' => $token])->assertSessionHasErrors('file_token');
        }
        $this->post(route('admin.shop.store'), $form + ['name' => 'Song B', 'file_token' => $this->upload('b.mp3', 'SONG B')])->assertSessionHasNoErrors();
        $b = Product::query()->where('name', 'Song B')->sole();
        $this->post("/admin/shop/{$b->id}/files", ['file_token' => $sample])->assertSessionHasErrors('file_token');
        // What people pay for in product A is not the sample or the preview of product B, also not an earlier version of it.
        $this->post("/admin/shop/{$a->id}/files", ['file_token' => $this->upload('a2.mp3', 'SONG A NEW')])->assertSessionHasNoErrors();
        foreach ([$song, $this->upload('again.mp3', 'SONG A'), $this->upload('again.mp3', 'SONG A NEW')] as $token) {
            $this->put(route('admin.shop.update', $b), $form + ['name' => 'Song B', 'sample_token' => $token])->assertSessionHasErrors('sample_token');
        }
        $this->put("/admin/shop/{$b->id}/files", ['updates' => 1, 'preview_token' => $this->upload('pages.pdf', 'SONG A')])->assertSessionHasErrors('preview_token');
        // Its own sample can still be replaced and taken away together with a new file.
        $this->put(route('admin.shop.update', $a), $form + ['name' => 'Song A', 'sample_token' => $this->upload('other.mp3', 'OTHER SAMPLE'), 'file_token' => $this->upload('a3.mp3', 'SAMPLE')])->assertSessionHasNoErrors();
        $this->put(route('admin.shop.update', $a), $form + ['name' => 'Song A', 'remove_sample' => '1', 'file_token' => $this->upload('a4.mp3', 'OTHER SAMPLE')])->assertSessionHasNoErrors();
        $this->assertSame(['OTHER SAMPLE', null], [Storage::disk('local')->get($a->refresh()->file_path), $a->sample_path]);
    }

    public function test_the_office_takes_a_download_away_gives_it_back_and_allows_more(): void
    {
        $this->rule($this->song(), ['most' => 1, 'days' => 10]);
        $order = $this->paidOrder();
        $this->get1($order)->assertOk();
        $this->travel(1)->hours();
        $this->get1($order)->assertRedirect();
        $at = "/admin/shop/orders/{$order->id}/files/{$order->items()->sole()->id}";
        $this->signIn($this->staff(Role::WarehouseManager))->put($at, ['do' => 'more'])->assertForbidden();
        $this->signIn($this->staff(Role::CustomerSupport));
        $this->get('/admin/shop/orders/'.$order->id)->assertOk()->assertSee('Downloaded 1 time');
        $this->put($at, ['do' => 'more'])->assertSessionHasNoErrors();
        $this->get1($order)->assertOk();
        $this->put($at, ['do' => 'stop']);
        $this->get1($order)->assertRedirect();
        $this->get('/shop/order/'.$order->uuid)->assertSee('This download is closed');
        $this->put($at, ['do' => 'open']);
        $this->get1($order)->assertOk();
        $this->travel(30)->days();
        $this->get1($order)->assertRedirect();
        $this->signIn($this->staff(Role::CustomerSupport))->put($at, ['do' => 'longer', 'days' => 7])->assertSessionHasNoErrors();
        $this->put($at, ['do' => 'more']);
        $this->get1($order)->assertOk();
        $this->assertSame(5, DB::table('audit_logs')->where('event', 'shop.file_right')->count());
    }

    public function test_a_new_version_reaches_buyers_and_the_old_one_stays_for_those_who_only_bought_that(): void
    {
        $song = $this->song();
        $all = $this->paidOrder();
        $this->rule($song, ['updates' => false]);
        $only = $this->paidOrder('eve@example.com');
        $this->signIn($this->staff(Role::Owner));
        $this->post("/admin/shop/{$song->id}/files", ['file_token' => $this->upload('song.wav', 'BETTER'), 'label' => '2.0', 'note' => 'Example: louder.'])->assertSessionHasNoErrors();
        $this->assertSame([[1, null, 'song.mp3'], [2, '2.0', 'song.wav']], ProductVersion::query()->orderBy('number')->get()->map(fn ($v) => [$v->number, $v->label, $v->file_name])->all());
        $this->assertSame('song.wav', $song->refresh()->file_name);
        $this->assertSame('BETTER', $this->get1($all)->assertOk()->getFile()->getContent());
        $this->assertSame('MUSIC', $this->get1($only)->assertOk()->getFile()->getContent());
        $this->get('/shop/order/'.$all->uuid)->assertSee('Version 2.0')->assertSee('Example: louder.');

        [$old, $new] = ProductVersion::query()->orderBy('number')->get()->all();
        $this->delete("/admin/shop/{$song->id}/files/{$old->id}")->assertSessionHasErrors('version');
        $this->delete("/admin/shop/{$song->id}/files/{$new->id}")->assertSessionHasErrors('version');
        $this->put("/admin/shop/{$song->id}/files/{$old->id}")->assertSessionHasNoErrors();
        $this->assertSame('song.mp3', $song->refresh()->file_name);
        $this->delete("/admin/shop/{$song->id}/files/{$new->id}")->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($new->file_path);
        Storage::disk('local')->assertExists('shop-files/a/song.mp3');
        app(ProductFiles::class)->prune();
        Storage::disk('local')->assertExists('shop-files/a/song.mp3');
    }

    public function test_replacing_the_file_on_the_product_form_keeps_the_old_one_as_a_version(): void
    {
        $song = $this->song();
        $this->assertSame(1, app(Versions::class)->current($song)?->number);
        $this->signIn($this->staff(Role::Owner))->put('/admin/shop/'.$song->id, ['name' => 'Mirror song', 'type' => 'music', 'prices' => ['NGN' => '3000'], 'published' => '1', 'file_token' => $this->upload('b.mp3', 'NEW')])->assertSessionHasNoErrors();
        $this->assertSame([1, 2], ProductVersion::query()->orderBy('number')->pluck('number')->all());
        Storage::disk('local')->assertExists('shop-files/a/song.mp3');
        $this->get("/admin/shop/{$song->id}/files")->assertOk()->assertSee('b.mp3')->assertSee('song.mp3');
    }

    public function test_only_buyers_who_asked_hear_of_a_new_version_and_only_once(): void
    {
        $song = $this->song();
        $yes = $this->paidOrder();
        $this->paidOrder('eve@example.com');
        $gone = $this->paidOrder('ben@example.com');
        foreach ([$yes, $gone] as $order) {
            $this->post("/shop/order/{$order->uuid}/files/{$order->items()->sole()->id}/news", ['tell' => 1])->assertRedirect('/shop/order/'.$order->uuid);
        }
        $gone->update(['status' => ShopOrder::REFUNDED]);
        $this->signIn($this->staff(Role::Owner))->post("/admin/shop/{$song->id}/files", ['file_token' => $this->upload('b.mp3', 'NEW'), 'note' => 'Example change.', 'tell' => 1])->assertSessionHasNoErrors();
        Mail::assertNotSent(ShopFileNews::class);
        $this->artisan('shop:files')->assertSuccessful();
        $this->artisan('shop:files')->assertSuccessful();
        Mail::assertSent(ShopFileNews::class, 1);
        Mail::assertSent(ShopFileNews::class, fn (ShopFileNews $mail) => $mail->hasTo('ada@example.com') && str_contains($text = $mail->render(), 'Example change.') && str_contains($text, '/shop/order/'.$yes->uuid));
        $this->post("/shop/order/{$yes->uuid}/files/{$yes->items()->sole()->id}/news", ['tell' => 0]);
        $this->post("/admin/shop/{$song->id}/files", ['file_token' => $this->upload('c.mp3', 'NEWER'), 'tell' => 1]);
        $this->artisan('shop:files');
        Mail::assertSent(ShopFileNews::class, 1);
    }

    public function test_the_owner_sets_the_rules_and_a_preview_everyone_may_open(): void
    {
        $song = $this->song(['name' => 'Example book', 'type' => 'digital', 'file_name' => 'book.pdf']);
        $this->get('/shop/preview/mirror-song')->assertNotFound();
        $this->signIn($this->staff(Role::WarehouseManager))->get("/admin/shop/{$song->id}/files")->assertForbidden();
        $this->signIn($this->staff(Role::ProductManager));
        $this->put("/admin/shop/{$song->id}/files", ['most' => 0])->assertSessionHasErrors('most');
        $this->put("/admin/shop/{$song->id}/files", ['most' => 3, 'days' => 365, 'licence' => 'Example words.', 'updates' => 1, 'preview_token' => $this->upload('pages.exe', 'X')])->assertSessionHasErrors('preview_token');
        Storage::disk('local')->put('shop-files/a/song.mp3', 'MUSIC');
        $this->put("/admin/shop/{$song->id}/files", ['updates' => 1, 'preview_token' => $this->upload('pages.pdf', 'MUSIC')])->assertSessionHasErrors('preview_token');
        $this->put("/admin/shop/{$song->id}/files", ['most' => 3, 'days' => 365, 'licence' => 'Example words.', 'updates' => 1, 'preview_token' => $this->upload('pages.pdf', '%PDF-1.4 two pages')])->assertSessionHasNoErrors();
        $this->get('/shop/mirror-song')->assertSee('Look inside')->assertSee('You can download it 3 times, for 365 days after you pay.')->assertSee('Example words.');
        $this->get('/shop/preview/mirror-song')->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Robots-Tag');
        $song->update(['published' => false]);
        $this->get('/shop/preview/mirror-song')->assertNotFound();
        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'currency' => 'NGN']);
        $this->get("/admin/shop/{$shirt->id}/files")->assertNotFound();
        $this->put("/admin/shop/{$song->id}/files", ['updates' => 1, 'remove_preview' => 1])->assertSessionHasNoErrors();
        $this->assertNull(ProductFileRule::query()->sole()->preview_path);
    }

    public function test_the_switch_lifts_limits_and_never_gives_back_what_was_refunded(): void
    {
        $this->rule($this->song(), ['most' => 1]);
        $order = $this->paidOrder();
        $this->get1($order)->assertOk();
        $this->travel(1)->hours();
        $this->get1($order)->assertRedirect();
        Setting::put('shop.switch.files', false);
        $this->get1($order)->assertOk();
        $this->get('/shop/mirror-song')->assertDontSee('You can download it');
        $order->update(['status' => ShopOrder::REFUNDED]);
        $this->get1($order)->assertNotFound();
    }

    public function test_a_buyer_reads_all_of_it_in_german(): void
    {
        $this->rule($this->song(), ['most' => 2, 'days' => 30, 'licence' => 'Beispieltext', 'preview_path' => 'shop-files/p/a.pdf', 'preview_name' => 'a.pdf']);
        $pages = [(string) $this->get('/shop/mirror-song')->getContent()];
        $order = $this->paidOrder();
        $page = function () use (&$pages, $order): void {
            $pages[] = (string) $this->get('/shop/order/'.$order->uuid)->assertOk()->getContent();
        };
        $page();
        $this->post("/shop/order/{$order->uuid}/files/{$order->items()->sole()->id}/link");
        $page();
        $this->post("/shop/order/{$order->uuid}/files/{$order->items()->sole()->id}/news", ['tell' => 1]);
        $page();
        $this->get1($order);
        $this->travel(1)->hours();
        $page();
        $this->get1($order);
        $this->travel(1)->hours();
        $page();
        $this->travel(40)->days();
        $page();
        ShopFileRight::query()->update(['stopped_at' => now()]);
        $page();
        $missing = [];
        foreach ($pages as $html) {
            foreach ($this->sentences($html) as $sentence) {
                if (preg_match('/[a-z]{3}/i', str_replace(['Mirror song', 'Beispieltext'], '', $sentence)) === 1 && $this->phrase('de', $sentence) === null) {
                    $missing[$sentence] = true;
                }
            }
        }
        $this->assertSame([], array_keys($missing));
    }
}
