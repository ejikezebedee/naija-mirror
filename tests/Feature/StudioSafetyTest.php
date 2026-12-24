<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\MakePrintFiles;
use App\Models\DesignFile;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\ShopCheckout;
use App\Services\Studio\Studio;
use App\Support\Cart;
use App\Support\Tables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** What must not go wrong around customers' designs: releases, closed sides, full disks, lost designs, failed print files. SIMULATION: practice payments. */
class StudioSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        config(['membership.gateway' => 'practice']);
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['USD' => 200], 'abroad' => ['USD' => 2500]]);
    }

    private function shirt(array $with = []): Product
    {
        $studio = ['areas' => ['front' => ['w' => 60, 'h' => 80, 'safe' => 2], 'back' => ['w' => 60, 'h' => 80, 'safe' => 2]], 'min_dpi' => 30, 'min_text' => 2, 'min_line' => 0.2, 'shirt' => '#ffffff', 'extra' => ['USD' => 500]];

        return Product::query()->create($with + ['name' => 'Plain shirt', 'slug' => 'plain-shirt', 'type' => 'clothing', 'price_minor' => 2000, 'currency' => 'USD', 'options' => ['M' => 3, 'L' => null], 'studio' => $studio, 'published' => true]);
    }

    private function text(string $words = 'Naija', array $with = []): array
    {
        return $with + ['id' => 'a', 'type' => 'text', 'x' => 30, 'y' => 40, 'text' => $words, 'font' => 'serif', 'size' => 8, 'colour' => '#0a5a28'];
    }

    private function save(array $sides): TestResponse
    {
        return $this->postJson('/studio/designs', ['product' => 'plain-shirt', 'name' => 'Mine', 'content' => ['sides' => $sides]]);
    }

    private function approve(string $id, int $revision = 1): TestResponse
    {
        return $this->postJson("/studio/designs/{$id}/approve", ['revision' => $revision, 'rights' => true]);
    }

    private function approved(string $words = 'Naija'): string
    {
        return $this->approve($this->save(['front' => [$this->text($words)]])->assertCreated()->json('id'))->assertCreated()->json('artwork');
    }

    private function add(?string $artwork, array $with = []): TestResponse
    {
        return $this->from('/cart')->post(route('shop.cart.add'), $with + ['product' => Product::query()->value('id'), 'option' => 'M', 'artwork' => $artwork]);
    }

    private function checkout(): TestResponse
    {
        return $this->from('/cart')->post(route('shop.checkout'), ['currency' => 'USD', 'email' => 'buyer@example.com', 'name' => 'Ada', 'street' => '1 Road', 'city' => 'Lagos', 'country' => 'NG', 'phone' => '0800']);
    }

    private function ordered(string $words = 'Naija'): ShopOrder
    {
        $this->add($this->approved($words))->assertSessionHasNoErrors();
        $this->checkout()->assertSessionHasNoErrors();

        return ShopOrder::query()->latest('id')->firstOrFail();
    }

    private function upload(): TestResponse
    {
        return $this->post('/studio/files', ['rights' => '1', 'file' => UploadedFile::fake()->image('logo.png', 300, 300)], ['Accept' => 'application/json']);
    }

    private function picture(string $file): array
    {
        return ['id' => 'b', 'type' => 'image', 'x' => 30, 'y' => 40, 'w' => 20, 'h' => 20, 'file' => $file];
    }

    private function asReader(string $hash): void
    {
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $hash, 'created_at' => now(), 'epoch' => 1]);
        $this->withSession(['reader_hash' => $hash, 'reader_epoch' => 1]);
    }

    public function test_the_shop_works_before_the_studios_tables_are_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking tables away would end the test database transaction here.');
        }
        (require database_path('migrations/2026_12_24_000600_design_studio.php'))->down();
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        // SQLite takes a column it does not know for a piece of text, where the live database stops with an error.
        $asked = [];
        DB::listen(function ($query) use (&$asked): void {
            if (preg_match('/artwork|design/', $query->sql)) {
                $asked[] = $query->sql;
            }
        });
        $shirt = Product::query()->create(['name' => 'Plain shirt', 'slug' => 'plain-shirt', 'type' => 'clothing', 'price_minor' => 2000, 'currency' => 'USD', 'options' => ['M' => 3], 'published' => true]);
        foreach (['/shop', '/shop/plain-shirt'] as $page) {
            $this->get($page)->assertOk();
        }
        $this->get('/shop/plain-shirt/design')->assertNotFound();
        $this->add(null)->assertSessionHasNoErrors();
        $this->get('/cart')->assertOk()->assertSee('Plain shirt');
        $this->checkout()->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->get(route('shop.order', $order->uuid))->assertOk();
        app(ShopCheckout::class)->markPaid($order, 'practice');
        $this->get(route('shop.order', $order->uuid))->assertOk();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertOk();
        $this->get(route('admin.shop.edit', $shirt))->assertOk();
        $this->assertSame([], array_values(array_filter($asked, fn (string $sql) => ! str_contains($sql, 'sqlite_master') && ! str_contains($sql, 'pragma'))));
    }

    public function test_a_side_that_was_closed_never_locks_a_design(): void
    {
        $shirt = $this->shirt();
        $id = $this->save(['front' => [$this->text()], 'back' => [$this->text('Behind')]])->assertCreated()->json('id');
        $empty = $this->save(['front' => [$this->text()], 'back' => []])->json('id');
        $studio = $shirt->studio;
        unset($studio['areas']['back']);
        $shirt->update(['studio' => $studio]);

        $this->getJson('/studio/designs/'.$id)->assertOk()->assertJsonPath('closed', ['Back'])->assertJsonMissingPath('content.sides.back')->assertJsonPath('content.sides.front.0.text', 'Naija');
        $this->getJson('/studio/designs/'.$empty)->assertOk()->assertJsonPath('closed', []);
        // A page that was open all the time still sends the empty side.
        $this->putJson('/studio/designs/'.$empty, ['revision' => 1, 'content' => ['sides' => ['front' => [$this->text('New')], 'back' => []]]])->assertOk();
        $this->putJson('/studio/designs/'.$id, ['revision' => 1, 'content' => ['sides' => ['front' => [], 'back' => [$this->text()]]]])->assertStatus(422)->assertJsonPath('message', 'Back can no longer be printed. Reload the page.');
        $this->approve($id)->assertCreated()->assertJsonPath('sides', ['front']);
    }

    public function test_approving_the_same_design_again_keeps_one_copy_and_old_ones_make_room(): void
    {
        $this->shirt();
        $file = $this->upload()->json('id');
        $id = $this->save(['front' => [$this->picture($file)]])->json('id');
        $first = $this->approve($id)->assertCreated()->json('artwork');
        $this->assertSame($first, $this->approve($id)->assertCreated()->json('artwork'));
        $this->add($first)->assertSessionHasNoErrors();
        $this->checkout()->assertSessionHasNoErrors();
        OrderArtwork::query()->toBase()->update(['created_at' => now()->subDay()]);
        $copy = (array) OrderArtwork::query()->toBase()->first();
        for ($n = 0; $n < Studio::MOST_APPROVALS; $n++) {
            OrderArtwork::query()->toBase()->insert(['id' => 100 + $n, 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'content' => '{"sides":{}}', 'created_at' => now()->subHours(2)] + $copy);
        }
        $this->approved('New');
        $this->assertSame(Studio::MOST_APPROVALS + 1, OrderArtwork::query()->count(), 'the ordered one does not count');
        $this->assertSame([1, 0], [OrderArtwork::query()->where('uuid', $first)->count(), OrderArtwork::query()->whereKey(100)->count()]);
    }

    public function test_nothing_is_saved_when_the_disk_is_almost_full(): void
    {
        $this->shirt();
        $id = $this->save(['front' => [$this->text()]])->json('id');
        config(['shop.studio_free_bytes' => PHP_INT_MAX]);
        $this->upload()->assertStatus(422);
        $this->approve($id)->assertStatus(422);
        $this->assertSame([0, 0, []], [DesignFile::query()->count(), OrderArtwork::query()->count(), Storage::disk('local')->allFiles()]);
    }

    public function test_only_two_pictures_are_worked_on_at_the_same_moment(): void
    {
        $this->shirt();
        config(['shop.studio_wait' => 0]);
        $locks = [Cache::lock('studio:heavy:0', 60), Cache::lock('studio:heavy:1', 60)];
        $this->assertTrue($locks[0]->get());
        $this->upload()->assertCreated();
        $this->assertTrue($locks[1]->get());
        $this->upload()->assertStatus(503);
        $locks[1]->release();
        $this->upload()->assertCreated();
    }

    public function test_a_picture_with_too_many_dots_is_refused_and_a_phones_photo_fits_in_a_pages_memory(): void
    {
        $this->shirt();
        $this->assertLessThanOrEqual(16_000_000, Studio::MOST_PIXELS);
        $path = (string) tempnam(sys_get_temp_dir(), 'pic');
        $photo = imagecreatetruecolor(4600, 3450);
        for ($n = 0; $n < 4600; $n += 23) {
            imagefilledrectangle($photo, $n, 0, $n + 11, 3449, random_int(0, 0xFFFFFF));
        }
        imagewebp($photo, $path, 80);
        unset($photo);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->post('/studio/files', ['rights' => '1', 'file' => new UploadedFile($path, 'photo.webp', 'image/webp', null, true)], ['Accept' => 'application/json'])->assertCreated();
        $this->assertLessThan(170 * 1024 * 1024, memory_get_peak_usage() - $before);
        imagepng(imagecreatetruecolor(4100, 4100), $path);
        $this->post('/studio/files', ['rights' => '1', 'file' => new UploadedFile($path, 'big.png', 'image/png', null, true)], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_the_oldest_unused_picture_makes_room_and_used_ones_stay(): void
    {
        $this->shirt();
        $used = $this->upload()->json('id');
        $this->save(['front' => [$this->picture($used)]])->assertCreated();
        $copy = (array) DesignFile::query()->toBase()->first();
        for ($n = 1; $n < Studio::MOST_FILES; $n++) {
            DesignFile::query()->toBase()->insert(['id' => 1000 + $n, 'uuid' => $uuid = (string) \Illuminate\Support\Str::uuid(), 'path' => "design-files/{$uuid}/picture.png"] + $copy);
        }
        $this->upload()->assertCreated();
        $this->assertSame([Studio::MOST_FILES, 1, 0], [DesignFile::query()->count(), DesignFile::query()->where('uuid', $used)->count(), DesignFile::query()->whereKey(1001)->count()]);
    }

    public function test_a_picture_of_an_earlier_version_is_kept(): void
    {
        $this->shirt();
        $file = $this->upload()->json('id');
        $this->asReader(str_repeat('b', 64));
        $id = $this->save(['front' => [$this->picture($file)]])->assertCreated()->json('id');
        $this->putJson('/studio/designs/'.$id, ['revision' => 1, 'content' => ['sides' => ['front' => [$this->text()]]]])->assertOk();
        $this->travel(31)->days();
        $this->artisan('shop:reconcile --all');
        $content = $this->getJson("/studio/designs/{$id}/versions/1")->assertOk()->json('content');
        $this->putJson('/studio/designs/'.$id, ['revision' => 2, 'content' => $content])->assertOk();
    }

    public function test_a_design_that_is_gone_cannot_be_ordered_and_an_ordered_one_is_never_deleted(): void
    {
        $this->shirt();
        $this->asReader($reader = str_repeat('c', 64));
        $this->add($this->approved());
        $lines = (new Cart(session()->driver()))->lines();
        $this->assertCount(1, $lines);
        OrderArtwork::query()->toBase()->delete();
        try {
            app(ShopCheckout::class)->order($lines, 'USD', 'buyer@example.com', ['name' => 'Ada', 'street' => '1 Road', 'city' => 'Lagos', 'country' => 'NG', 'phone' => '0800', 'region' => '', 'postcode' => ''], 'visitor');
            $this->fail('A design that is gone was sold.');
        } catch (ValidationException) {
        }
        $this->assertSame(0, ShopOrder::query()->count());

        $this->ordered('Kept');
        $artwork = OrderArtwork::query()->sole();
        $this->travel(40)->days();
        $this->artisan('shop:reconcile')->assertSuccessful();
        app(Studio::class)->prune();
        app(Studio::class)->forget($reader);
        $this->assertTrue($artwork->refresh()->isIntact());
        $this->assertTrue(Storage::disk('local')->exists($artwork->picturePath('front')));
    }

    public function test_a_damaged_or_missing_picture_is_never_printed(): void
    {
        $this->shirt();
        $id = $this->save(['front' => [$this->picture($this->upload()->json('id'))]])->json('id');
        $this->approve($id)->assertCreated();
        $artwork = OrderArtwork::query()->sole();
        $this->assertTrue($artwork->isIntact());
        $path = array_values($artwork->files)[0]['path'];
        Storage::disk('local')->put($path, 'something else');
        $this->assertFalse($artwork->isIntact());
        Storage::disk('local')->delete($path);
        $this->assertFalse($artwork->isIntact());
    }

    public function test_an_orders_page_gives_only_its_own_designs(): void
    {
        $this->shirt();
        $a = $this->ordered('One');
        (new Cart(session()->driver()))->clear();
        $b = $this->ordered('Two');
        $this->assertNotSame($a->id, $b->id);
        $item = $b->items()->value('id');
        $this->get(route('shop.order.design', [$b->uuid, $item, 'front']))->assertOk();
        $this->get(route('shop.order.design', [$a->uuid, $item, 'front']))->assertNotFound();
        $this->signIn($this->staff(Role::Owner));
        $this->get(route('admin.shop.order.design', [$b, $item, 'front', 'picture']))->assertOk();
        $this->get(route('admin.shop.order.design', [$a, $item, 'front', 'picture']))->assertNotFound();
    }

    public function test_the_version_before_this_one_never_takes_a_design_for_a_plain_shirt(): void
    {
        $this->shirt();
        $this->add($this->approved())->assertSessionHasNoErrors();
        // The older version reads only this list.
        $this->assertSame([], (array) session('shop.cart', []));
        $this->checkout()->assertSessionHasNoErrors();
        $item = ShopOrder::query()->sole()->items()->sole();
        $this->assertSame('Plain shirt, own design', $item->name);
        $this->assertSame('Plain shirt, own design, M', $item->label());
    }

    public function test_the_cart_says_so_when_something_left_it(): void
    {
        $this->shirt();
        $this->add(null)->assertSessionHasNoErrors();
        $this->add($this->approved(), ['quantity' => 2])->assertSessionHasNoErrors();
        $this->get('/cart')->assertDontSee('has changed since');
        Product::query()->sole()->update(['options' => ['M' => 1, 'L' => null]]);
        $this->get('/cart')->assertSee('has changed since')->assertDontSee('Your own design');
    }

    public function test_after_signing_out_the_next_person_does_not_get_the_design(): void
    {
        $this->shirt();
        $this->asReader(str_repeat('d', 64));
        $this->add($this->approved());
        $this->get('/cart')->assertSee('Your own design');
        session()->forget(['reader_hash', 'reader_epoch']);
        session()->save();
        $this->get('/cart')->assertDontSee('Your own design');
        $this->checkout();
        $this->assertSame(0, ShopOrder::query()->count());
    }

    public function test_free_designs_count_as_free_orders(): void
    {
        $shirt = $this->shirt(['price_minor' => 0]);
        $shirt->update(['studio' => ['extra' => ['USD' => 0]] + $shirt->studio]);
        Setting::put('shop.delivery', ['home' => ['USD' => 0], 'abroad' => ['USD' => 0]]);
        for ($n = 0; $n < 6; $n++) {
            $this->add($this->approved('Free '.$n), ['option' => 'L'])->assertSessionHasNoErrors();
            $last = $this->checkout();
            $this->travel(2)->minutes();
        }
        $last->assertSessionHasErrors('email');
        $this->assertSame(5, ShopOrder::query()->count());
    }

    public function test_staff_see_when_print_files_failed_get_what_there_is_and_can_try_again(): void
    {
        $this->shirt();
        $order = $this->ordered();
        $artwork = OrderArtwork::query()->sole();
        Queue::fake();
        app(ShopCheckout::class)->markPaid($order, 'practice');
        $this->artisan('shop:reconcile');
        Queue::assertPushed(MakePrintFiles::class, 1);
        Storage::disk('local')->put($artwork->printPath('front', 'png'), 'made');
        (new MakePrintFiles($artwork->id))->failed(new \RuntimeException('no room'));

        $this->travel(2)->hours();
        $this->artisan('shop:reconcile');
        Queue::assertPushed(MakePrintFiles::class, 1);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertSee('could not be made')->assertDontSee('being made')
            ->assertSee(route('admin.shop.order.design', [$order, $order->items()->value('id'), 'front', 'png']), false)
            ->assertDontSee(route('admin.shop.order.design', [$order, $order->items()->value('id'), 'front', 'pdf']), false);
        $this->post(route('admin.shop.order.prints', $order))->assertRedirect();
        Queue::assertPushed(MakePrintFiles::class, 2);
        $this->assertFalse($artwork->hasFailed());
        $this->signIn($this->staff(Role::Author))->post(route('admin.shop.order.prints', $order))->assertForbidden();
    }

    public function test_the_privacy_page_and_the_readers_copy_name_the_designs(): void
    {
        Setting::put(\App\Support\ShopSwitch::Studio->key(), false);
        $this->get('/privacy')->assertOk()->assertDontSee('design a T-shirt');
        Setting::put(\App\Support\ShopSwitch::Studio->key(), true);
        $this->shirt();
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/privacy')->assertSee('If you design a T-shirt')->assertSee(Studio::KEPT.' days');
        $this->asReader(str_repeat('e', 64));
        $this->approved('Mine to keep');
        $this->assertStringContainsString('"approved_designs"', (string) $this->get(route('reader.data'))->streamedContent());
    }
}
