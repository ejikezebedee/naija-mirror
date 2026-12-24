<?php

namespace Tests\Feature;

use App\Models\Design;
use App\Models\DesignFile;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Media\MalwareScanner;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/** Customers design a T-shirt: their pictures, saved designs and the approval that is printed. Print sizes here are examples. */
class StudioTest extends TestCase
{
    use RefreshDatabase;

    public const STUDIO = ['areas' => ['front' => ['w' => 300, 'h' => 400, 'safe' => 10], 'back' => ['w' => 300, 'h' => 400, 'safe' => 10]],
        'min_dpi' => 150, 'min_text' => 5, 'min_line' => 0.5, 'extra' => ['USD' => 500]];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Plain shirt', 'slug' => 'plain-shirt', 'type' => 'clothing', 'price_minor' => 2000, 'currency' => 'USD', 'options' => ['M' => null], 'studio' => self::STUDIO, 'published' => true]);
    }

    private function text(array $with = []): array
    {
        return $with + ['id' => 'a1', 'type' => 'text', 'x' => 150, 'y' => 200, 'text' => 'Naija', 'font' => 'serif', 'size' => 20, 'colour' => '#0a5a28'];
    }

    private function save(array $objects, array $with = []): TestResponse
    {
        return $this->postJson('/studio/designs', $with + ['product' => 'plain-shirt', 'name' => 'Mine', 'content' => ['sides' => ['front' => $objects]]]);
    }

    private function upload(?UploadedFile $file = null, array $with = ['rights' => '1']): TestResponse
    {
        return $this->post('/studio/files', $with + ['file' => $file ?? UploadedFile::fake()->image('logo.png', 900, 900)], ['Accept' => 'application/json']);
    }

    private function stranger(): void
    {
        $this->flushSession();
    }

    private function asReader(string $hash): void
    {
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $hash, 'created_at' => now(), 'epoch' => 1]);
        $this->withSession(['reader_hash' => $hash, 'reader_epoch' => 1]);
    }

    public function test_only_a_product_with_print_sizes_has_a_studio(): void
    {
        $shirt = $this->shirt(['studio' => null]);
        $this->get('/shop/plain-shirt/design')->assertNotFound();
        $this->save([$this->text()])->assertNotFound();
        $shirt->update(['studio' => self::STUDIO]);
        $this->get('/shop/plain-shirt/design')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Cache-Control', 'no-store, private');
        Setting::put(ShopSwitch::Studio->key(), false);
        $this->get('/shop/plain-shirt/design')->assertNotFound();
        Setting::put(ShopSwitch::Studio->key(), true);
        $shirt->update(['published' => false]);
        $this->get('/shop/plain-shirt/design')->assertNotFound();
    }

    public function test_a_design_is_saved_and_only_its_maker_opens_it(): void
    {
        $this->shirt();
        $id = $this->save([$this->text()])->assertCreated()->assertJsonPath('revision', 1)->assertJsonPath('problems', [])->json('id');
        $this->getJson('/studio/designs/'.$id)->assertOk()->assertJsonPath('content.sides.front.0.text', 'Naija')->assertHeader('Cache-Control', 'no-store, private');
        $this->stranger();
        $this->getJson('/studio/designs/'.$id)->assertNotFound();
        $this->putJson('/studio/designs/'.$id, ['revision' => 1, 'content' => ['sides' => []]])->assertNotFound();
        $this->deleteJson('/studio/designs/'.$id)->assertNotFound();
        $this->postJson("/studio/designs/{$id}/approve", ['revision' => 1, 'rights' => true])->assertNotFound();
        $this->get("/studio/designs/{$id}/picture/front")->assertNotFound();
        $this->assertSame(1, Design::query()->count());
    }

    public function test_a_second_window_does_not_overwrite_the_first_and_older_versions_stay(): void
    {
        $this->shirt();
        $id = $this->save([$this->text()])->json('id');
        $this->travel(10)->minutes();
        $this->putJson('/studio/designs/'.$id, ['revision' => 1, 'content' => ['sides' => ['front' => [$this->text(['text' => 'Second'])]]]])->assertOk()->assertJsonPath('revision', 2);
        $this->putJson('/studio/designs/'.$id, ['revision' => 1, 'content' => ['sides' => ['front' => [$this->text(['text' => 'Late'])]]]])->assertStatus(409);
        $this->getJson('/studio/designs/'.$id)->assertJsonPath('content.sides.front.0.text', 'Second')->assertJsonPath('versions.0.revision', 1);
        $this->getJson("/studio/designs/{$id}/versions/1")->assertOk()->assertJsonPath('content.sides.front.0.text', 'Naija');
    }

    public function test_a_design_made_before_signing_in_moves_to_the_account(): void
    {
        $this->shirt();
        $id = $this->save([$this->text()])->json('id');
        $this->asReader($reader = str_repeat('a', 64));
        $this->getJson('/studio/designs/'.$id)->assertOk();
        $this->stranger();
        $this->getJson('/studio/designs/'.$id)->assertNotFound();
        $this->asReader($reader);
        $this->getJson('/studio/designs/'.$id)->assertOk();
        $this->getJson('/studio/designs')->assertOk()->assertJsonPath('designs.0.id', $id);
    }

    public function test_a_picture_needs_the_right_to_use_it_and_stays_private(): void
    {
        $this->shirt();
        $this->upload(null, [])->assertStatus(422)->assertJsonValidationErrors('rights');
        $id = $this->upload()->assertCreated()->assertJsonPath('width', 900)->json('id');
        $this->assertNotNull(DesignFile::query()->sole()->rights_at);
        $this->get('/studio/files/'.$id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->save([['id' => 'b', 'type' => 'image', 'x' => 150, 'y' => 200, 'w' => 100, 'h' => 100, 'file' => $id]])->assertCreated();
        $this->stranger();
        $this->get('/studio/files/'.$id)->assertNotFound();
        $this->save([['id' => 'b', 'type' => 'image', 'x' => 150, 'y' => 200, 'w' => 100, 'h' => 100, 'file' => $id]])->assertStatus(422);
    }

    public function test_only_checked_real_pictures_are_kept_and_nothing_hidden_in_them(): void
    {
        $this->shirt();
        $svg = UploadedFile::fake()->createWithContent('logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->upload($svg)->assertStatus(422);
        $path = (string) tempnam(sys_get_temp_dir(), 'pic');
        imagejpeg(imagecreatetruecolor(400, 400), $path);
        file_put_contents($path, '<?php echo "hidden"; ?>', FILE_APPEND);
        $this->upload(new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true))->assertCreated();
        foreach (Storage::disk('local')->allFiles('design-files') as $file) {
            $this->assertStringNotContainsString('hidden', (string) Storage::disk('local')->get($file));
        }
        config(['media.allow_unscanned' => false]);
        $this->upload()->assertStatus(422);
        $this->app->instance(MalwareScanner::class, new class implements MalwareScanner
        {
            public function scan(string $absolutePath): array
            {
                return ['status' => 'infected', 'detail' => 'Test'];
            }
        });
        $this->upload()->assertStatus(422);
        $this->assertSame(1, DesignFile::query()->count());
    }

    public function test_an_approved_design_never_changes(): void
    {
        $this->shirt();
        $file = $this->upload()->json('id');
        $objects = [$this->text(), ['id' => 'b', 'type' => 'image', 'x' => 150, 'y' => 100, 'w' => 100, 'h' => 100, 'file' => $file]];
        $id = $this->save($objects)->json('id');
        $this->postJson("/studio/designs/{$id}/approve", ['revision' => 1])->assertStatus(422)->assertJsonValidationErrors('rights');
        $this->postJson("/studio/designs/{$id}/approve", ['revision' => 7, 'rights' => true])->assertStatus(409);
        $this->postJson("/studio/designs/{$id}/approve", ['revision' => 1, 'rights' => true])->assertCreated()->assertJsonPath('sides', ['front']);
        $artwork = OrderArtwork::query()->sole();
        $before = [$artwork->content, $artwork->sha256, stream_get_contents($artwork->printFile('front', 'png', 72))];

        $this->putJson('/studio/designs/'.$id, ['revision' => 1, 'content' => ['sides' => ['front' => [$this->text(['text' => 'Other'])]]]])->assertOk();
        $this->deleteJson('/studio/designs/'.$id)->assertNoContent();
        $this->deleteJson('/studio/files/'.$file)->assertNoContent();
        Product::query()->sole()->update(['studio' => null]);
        $artwork = OrderArtwork::query()->sole();
        $this->assertSame($before, [$artwork->content, $artwork->sha256, stream_get_contents($artwork->printFile('front', 'png', 72))]);
        $this->assertTrue($artwork->isIntact());
        $this->expectException(LogicException::class);
        $artwork->update(['content' => ['sides' => []]]);
    }

    public function test_a_design_that_would_print_badly_or_is_empty_cannot_be_approved(): void
    {
        $this->shirt();
        $id = $this->save([$this->text(['size' => 3])])->assertCreated()->assertJsonPath('problems.0.problem', 'text_size')->json('id');
        $this->postJson("/studio/designs/{$id}/approve", ['revision' => 1, 'rights' => true])->assertStatus(422);
        $empty = $this->save([])->json('id');
        $this->postJson("/studio/designs/{$empty}/approve", ['revision' => 1, 'rights' => true])->assertStatus(422);
        $this->assertSame(0, OrderArtwork::query()->count());
    }

    public function test_the_server_draws_the_picture_the_customer_approves(): void
    {
        $this->shirt();
        $id = $this->save([$this->text()])->json('id');
        $image = imagecreatefromstring((string) $this->get("/studio/designs/{$id}/picture/front")->assertOk()->assertHeader('Content-Type', 'image/png')->getContent());
        $this->assertEqualsWithDelta(0.75, imagesx($image) / imagesy($image), 0.01);
        $this->get("/studio/designs/{$id}/picture/sleeve")->assertNotFound();
    }

    public function test_deleting_the_account_deletes_its_designs_and_pictures(): void
    {
        $this->shirt();
        $this->asReader(str_repeat('c', 64));
        $file = $this->upload()->json('id');
        $id = $this->save([['id' => 'b', 'type' => 'image', 'x' => 150, 'y' => 200, 'w' => 100, 'h' => 100, 'file' => $file]])->json('id');
        $this->postJson("/studio/designs/{$id}/approve", ['revision' => 1, 'rights' => true])->assertCreated();
        $this->assertStringContainsString('"designs"', (string) $this->get(route('reader.data'))->streamedContent());
        $this->delete(route('reader.delete'), ['sure' => '1'])->assertRedirect();
        $this->assertSame([0, 0, 0, []], [Design::query()->count(), DesignFile::query()->count(), OrderArtwork::query()->count(), Storage::disk('local')->allFiles()]);
    }

    public function test_designs_of_visitors_and_unused_pictures_are_deleted_after_a_month(): void
    {
        $this->shirt();
        $file = $this->upload()->json('id');
        $visitor = $this->save([['id' => 'b', 'type' => 'image', 'x' => 150, 'y' => 200, 'w' => 100, 'h' => 100, 'file' => $file]])->json('id');
        $this->postJson("/studio/designs/{$visitor}/approve", ['revision' => 1, 'rights' => true])->assertCreated();
        $this->stranger();
        $this->asReader(str_repeat('b', 64));
        $kept = $this->save([$this->text()])->json('id');
        $this->travel(29)->days();
        $this->artisan('shop:reconcile --all');
        $this->assertSame([2, 1, 1], [Design::query()->count(), DesignFile::query()->count(), OrderArtwork::query()->count()]);
        $this->travel(2)->days();
        $this->artisan('shop:reconcile --all');
        $this->assertSame([$kept], Design::query()->pluck('uuid')->all());
        $this->assertSame([0, 0, []], [DesignFile::query()->count(), OrderArtwork::query()->count(), Storage::disk('local')->allFiles()]);
    }
}
