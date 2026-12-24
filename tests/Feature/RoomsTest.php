<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentCache;
use App\Services\Seo\SitemapService;
use App\Support\Rooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The rooms beside the news (owner's brief of 2026-12-22): Watch, the shop, the YouTube button, shows and About. */
class RoomsTest extends TestCase
{
    use RefreshDatabase;

    private function story(string $slug, array $with = []): Article
    {
        $category = Category::query()->firstOrCreate(['slug' => 'culture'], ['name' => 'Culture', 'description' => 'Culture.']);

        return Article::query()->create($with + ['user_id' => (User::query()->first() ?? $this->staff(Role::Owner))->id, 'category_id' => $category->id,
            'title' => 'Story '.$slug, 'slug' => $slug, 'excerpt' => 'Summary.', 'body' => 'Text.', 'status' => 'published', 'kind' => 'news',
            'publish_at' => now()->subHour(), 'first_published_at' => now()->subHour(), 'content_updated_at' => now()->subHour(), 'indexable' => true]);
    }

    private function product(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Mirror shirt', 'slug' => 'mirror-shirt', 'type' => 'clothing',
            'price_minor' => 850000, 'currency' => 'NGN', 'published' => true]);
    }

    private function form(array $with = []): array
    {
        return $with + ['name' => 'A song', 'type' => 'music', 'prices' => ['USD' => '12.50'], 'published' => '1'];
    }

    public function test_menus_do_not_lead_to_empty_rooms(): void
    {
        $this->get('/')->assertOk()->assertDontSee('href="'.route('videos').'"', false)->assertDontSee('href="'.route('shop').'"', false)
            ->assertDontSee('yt-button', false);
        $this->get('/videos')->assertOk()->assertSee('The first video will appear here');
        $this->get('/shop')->assertOk()->assertSee('The shop opens with its first product.');
    }

    public function test_the_video_room_lists_only_visible_stories_with_a_video_and_shelves_by_topic(): void
    {
        $film = $this->story('film', ['video_url' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ']);
        $film->tags()->attach(Tag::query()->create(['name' => 'Documentaries', 'slug' => 'documentaries']));
        $this->story('draft-film', ['video_url' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'status' => 'draft']);
        $this->story('text-only');
        app(ContentCache::class)->bump();

        $this->get('/videos')->assertOk()->assertSee('Story film')->assertDontSee('Story draft-film')->assertDontSee('Story text-only')
            ->assertSee('id="shelf-documentaries"', false)->assertDontSee('id="shelf-interviews"', false);
        $this->get('/')->assertOk()->assertSee('href="'.route('videos').'"', false);
        $this->assertStringContainsString(route('videos'), (string) json_encode(iterator_to_array((new \ReflectionMethod(SitemapService::class, 'pages'))->invoke(app(SitemapService::class)), false), JSON_UNESCAPED_SLASHES));
    }

    public function test_the_shop_shows_shown_products_by_kind_with_a_buy_link_only_when_there_is_a_checkout(): void
    {
        $this->product(['buy_url' => 'https://pay.example.test/shirt', 'other_prices' => ['USD' => 600, 'EUR' => 550]]);
        $this->product(['name' => 'Mirror song', 'slug' => 'mirror-song', 'type' => 'music', 'price_minor' => 1250, 'currency' => 'USD']);
        $this->product(['name' => 'Hidden guide', 'slug' => 'hidden-guide', 'type' => 'digital', 'published' => false]);
        app(ContentCache::class)->bump();

        $this->get('/shop')->assertOk()->assertSee('₦8,500')->assertSee('About $6')->assertSee('About €5.50')->assertSee('$12.50')->assertDontSee('Hidden guide');
        $this->get('/shop?type=music')->assertOk()->assertSee('/shop/mirror-song"', false)->assertDontSee('<h2><a href="'.route('shop.product', 'mirror-shirt'), false);
        $this->get('/shop?type[]=music')->assertOk();
        $this->get('/shop/mirror-shirt')->assertOk()->assertSee('class="buy-button" href="https://pay.example.test/shirt"', false);
        $this->get('/shop/mirror-song')->assertOk()->assertSee('Available soon')->assertDontSee('buy-button', false);
        $this->get('/shop/hidden-guide')->assertNotFound();
        $this->get('/')->assertSee('href="'.route('shop').'"', false);
    }

    public function test_the_shop_can_be_switched_off(): void
    {
        $this->product();
        Setting::put('features.shop', false);
        $this->get('/shop')->assertNotFound();
        $this->get('/shop/mirror-shirt')->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('href="'.route('shop').'"', false);
    }

    public function test_the_newsroom_adds_changes_and_deletes_products(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.shop.store'), $this->form(['prices' => ['USD' => '12.50', 'EUR' => '11', 'NGN' => ''], 'picture' => UploadedFile::fake()->image('song.jpg', 900, 900)]))
            ->assertRedirect(route('admin.shop'))->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $this->assertSame(['a-song', 1250, 'USD', true], [$product->slug, $product->price_minor, $product->currency, $product->published]);
        $this->assertSame(['EUR' => 1100], $product->other_prices);
        $this->assertNotNull($product->media_id);

        $this->signIn($owner)->get(route('admin.shop'))->assertOk()->assertSee('A song');
        $this->signIn($owner)->get(route('admin.shop.edit', $product))->assertOk();
        $this->signIn($owner)->put(route('admin.shop.update', $product), $this->form(['name' => 'New name', 'published' => '0']))->assertSessionHasNoErrors();
        $product->refresh();
        $this->assertSame(['New name', 'a-song', false], [$product->name, $product->slug, $product->published]);
        $this->assertNotNull($product->media_id, 'saving without a new picture keeps the old one');

        $this->signIn($owner)->post(route('admin.shop.store'), $this->form())->assertSessionHasNoErrors();
        $this->assertTrue(Product::query()->where('slug', 'a-song-2')->exists());
        $this->signIn($owner)->delete(route('admin.shop.destroy', $product))->assertRedirect();
        $this->assertSame(1, Product::query()->count());
    }

    public function test_product_form_refuses_unsafe_links_and_people_without_the_permission(): void
    {
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.store'), $this->form(['buy_url' => 'javascript:alert(1)']))->assertSessionHasErrors('buy_url');
        $this->signIn($this->staff(Role::Author))->post(route('admin.shop.store'), $this->form())->assertForbidden();
        $this->signIn(User::query()->where('role', 'author')->firstOrFail())->get(route('admin.shop'))->assertForbidden();
        $this->assertSame(0, Product::query()->count());
        $this->assertContains('commercial_manager', Role::PERMISSIONS['shop.manage']);
    }

    public function test_the_youtube_button_opens_the_channel_with_the_subscribe_question(): void
    {
        Setting::put('social.youtube_url', 'https://www.youtube.com/@naija-mirror');
        $this->get('/')->assertOk()->assertSee('href="https://www.youtube.com/@naija-mirror?sub_confirmation=1"', false);
        foreach (['https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'http://www.youtube.com/@a', 'https://youtube.com.evil.test/@a', 'javascript:alert(1)'] as $bad) {
            $this->assertFalse(Rooms::isChannel($bad), $bad);
        }
    }

    public function test_weekly_shows_come_from_the_settings(): void
    {
        $this->story('lead');
        Setting::put('show.schedule', "Mondays | The Mirror Talk | Long conversation\nnot a show\nFridays | Songs");
        $this->assertCount(2, Rooms::schedule());
        $this->get('/')->assertOk()->assertSee('The Mirror Talk')->assertDontSee('not a show');
    }

    public function test_the_about_page_shows_the_editor_and_their_picture_once_approved(): void
    {
        $photo = Media::query()->create(['uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'me.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 900, 'height' => 1200, 'sha256' => hash('sha256', 'me'), 'alt' => 'The editor', 'credit' => 'Own', 'license' => 'Own', 'scan_status' => 'clean',
            'uploaded_by' => $this->staff(Role::Owner)->id, 'variants' => [['format' => 'jpeg', 'width' => 900, 'height' => 1200, 'path' => 'media/me/900.jpg']]]);
        Setting::put('contact.editor_in_chief', 'Ada Editor');
        Setting::put('about.headline', 'News for our people');
        $this->get('/about')->assertOk()->assertSee('News for our people')->assertDontSee('about-photo', false);
        Setting::put('about.photo_media_id', $photo->id);
        $this->get('/about')->assertOk()->assertSee('about-photo', false)->assertSee('Ada Editor');
    }
}
