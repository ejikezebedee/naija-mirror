<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Media;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductQuestion;
use App\Models\ProductReview;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Security\Totp;
use App\Services\Shop\Returns\ReturnRules;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\ShopFront;
use App\Services\Shop\Stock;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A pretend shop for the browser checks (tests/e2e/shop.spec.js) and for measuring its pages (tests/perf). Every product is
 * made up and called "Example", every price is test data, every picture is drawn here, and no money moves: orders are paid with
 * the practice payment. Only on a local or testing installation with an empty shop: it refuses to run anywhere else. What the
 * checks need to find it again (addresses of orders, a fresh office account) goes to storage/framework/testing/e2e-shop.json,
 * outside git.
 */
class E2eShopSeeder extends Seeder
{
    private const FILE = 'framework/testing/e2e-shop.json';

    /** @var array<string, string> what buyers type at the checkout */
    private const ADDRESS = ['name' => 'Example Buyer', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => 'Enugu', 'postcode' => '', 'phone' => '+234 800 000 0000'];

    /** @var list<string> */
    private array $drawn = [];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The pretend shop is only for local or testing installations.');
        }
        if (Product::query()->exists()) {
            throw new RuntimeException('There are products already. The pretend shop needs an empty database (php artisan migrate:fresh --seed).');
        }
        // Emails of the orders made here go nowhere, and they are paid with the practice payment, whatever this copy is set to.
        config(['mail.default' => 'array', 'membership.gateway' => 'practice', 'media.allow_unscanned' => true]);
        $this->forgetOldPictures();
        is_dir(public_path('storage')) || Artisan::call('storage:link');

        $password = Str::random(32);
        $secret = app(Totp::class)->generateSecret();
        $owner = User::updateOrCreate(['email' => 'e2e-office@example.invalid'], ['name' => 'E2E Office', 'password' => $password, 'role' => Role::Owner->value]);
        $owner->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => now(), 'mfa_last_used_step' => null, 'is_active' => true])->save();

        $this->settings();
        $products = $this->products($owner);
        $orders = $this->orders($products);
        app(ContentCache::class)->bump();

        $file = storage_path(self::FILE);
        is_dir(dirname($file)) || mkdir(dirname($file), 0700, true);
        file_put_contents($file, json_encode(['email' => $owner->email, 'password' => $password, 'totp_secret' => $secret, 'orders' => $orders, 'pictures' => $this->drawn], JSON_PRETTY_PRINT));
        @chmod($file, 0600);
    }

    /** The folders the last run of this seeder made, so they do not pile up. */
    private function forgetOldPictures(): void
    {
        $old = is_file($file = storage_path(self::FILE)) ? json_decode((string) file_get_contents($file), true) : null;
        foreach (array_filter($old['pictures'] ?? [], Str::isUuid(...)) as $uuid) {
            Storage::disk('public')->deleteDirectory('media/'.$uuid);
            Storage::disk('local')->deleteDirectory('media-staging/'.$uuid);
        }
    }

    private function settings(): void
    {
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['USD' => 500, 'NGN' => 200000, 'EUR' => 450], 'abroad' => ['USD' => 2500, 'NGN' => 2500000, 'EUR' => 2300]]);
        Setting::put('shop.standard', ['home' => 'Example: 3 to 5 days', 'abroad' => 'Example: 10 to 20 days']);
        Setting::put('shop.wrap', ['USD' => 300, 'NGN' => 100000]);
        Setting::put('shop.terms', "Example words about delivery.\nExample words about returns.");
        Setting::put(ReturnRules::KEY, ['days' => 14, 'pays' => 'buyer', 'pays_fault' => 'shop', 'address' => "Example Shop\n2 Example Road\nLagos", 'own' => null, 'files' => null]);
        // Without these the pages for companies and for partners are closed.
        Setting::put('shop.wholesale.words', 'Example words for companies.');
        Setting::put('shop.affiliate', ['rate' => 5, 'days' => 30, 'least' => [], 'discount' => null, 'terms' => 'Example words for partners.']);
        ShopDiscount::query()->create(['name' => 'Example discount', 'code' => 'EXAMPLE10', 'kind' => 'percent', 'percent' => 10, 'active' => true]);
    }

    /** @return array<string, Product> */
    private function products(User $owner): array
    {
        $picture = fn (string $name, array $colour, bool $back = false): int => $this->picture($owner, $name, $colour, $back)->id;
        $green = $picture('green shirt, front', [36, 92, 66]);
        $behind = $picture('green shirt, back', [36, 92, 66], true);
        $blue = $picture('blue shirt', [44, 74, 140]);
        $sand = $picture('sand-coloured shirt', [196, 170, 122]);
        $red = $picture('red cover', [150, 44, 44]);

        $collection = ProductCollection::query()->create(['name' => 'Example Collection', 'slug' => 'example-collection']);
        $file = 'shop-files/e2e/example-guide.pdf';
        Storage::disk('local')->put($file, "%PDF-1.4\n% An example file for the browser checks.\n");
        $shirt = ['type' => 'clothing', 'price_minor' => 2500, 'currency' => 'USD', 'other_prices' => ['NGN' => 3500000, 'EUR' => 2300], 'published' => true, 'design_preview' => false];
        $paper = ['type' => 'digital', 'price_minor' => 900, 'currency' => 'USD', 'other_prices' => ['NGN' => 1200000, 'EUR' => 800], 'published' => true, 'file_path' => $file, 'file_name' => 'example-guide.pdf', 'file_size' => 51];
        $list = [
            'front-back' => $shirt + ['name' => 'Example Front and Back Shirt', 'media_id' => $green, 'pictures' => ['back' => $behind], 'options' => ['S' => 500, 'M' => 500, 'L' => 0, 'XL' => 3], 'size_guide' => ['S' => [50, 70], 'M' => [52, 72], 'L' => [55, 74], 'XL' => [58, 76]],
                'colour' => 'Green', 'summary' => 'A made-up shirt with a picture on both sides.', 'description' => "Example words about a shirt that does not exist.\nA second line of them.", 'details' => "Example fact one\nExample fact two", 'specs' => ['material' => 'Cotton', 'brand' => 'Example'], 'tags' => ['Example'], 'collection_id' => $collection->id,
                'studio' => ['areas' => ['front' => ['w' => 300, 'h' => 400, 'safe' => 10], 'back' => ['w' => 300, 'h' => 400, 'safe' => 10]], 'min_dpi' => 150, 'min_text' => 5, 'min_line' => 0.5, 'extra' => ['USD' => 500, 'NGN' => 700000, 'EUR' => 460]]],
            'blue' => ['price_minor' => 1900, 'other_prices' => ['NGN' => 2600000, 'EUR' => 1700]] + $shirt + ['name' => 'Example Blue Shirt', 'media_id' => $blue, 'options' => ['S' => 500, 'M' => 500], 'colour' => 'Blue', 'summary' => 'A made-up shirt in blue.', 'specs' => ['material' => 'Linen']],
            'sold-out' => $shirt + ['name' => 'Example Sold-out Shirt', 'media_id' => $sand, 'options' => ['S' => 0, 'M' => 0], 'colour' => 'Sand'],
            'guide' => $paper + ['name' => 'Example Digital Guide', 'media_id' => $red, 'summary' => 'A made-up file to download.'],
            'free' => ['price_minor' => 0, 'other_prices' => null] + $paper + ['name' => 'Example Free Sheet', 'summary' => 'A made-up file that costs nothing.'],
            'design' => ['design_preview' => true] + $shirt + ['name' => 'Example Design Shirt', 'media_id' => $sand, 'options' => ['S' => 500, 'M' => 500], 'colour' => 'Sand', 'collection_id' => $collection->id],
            'song' => $paper + ['name' => 'Example Song', 'media_id' => $red],
            'long' => $shirt + ['name' => 'Example Shirt with a Long Name to See how Long Names Break', 'media_id' => $blue, 'options' => ['M' => 500], 'colour' => 'Blue'],
            'soon' => ['price_minor' => null, 'other_prices' => null] + $shirt + ['name' => 'Example Shirt for Later', 'media_id' => $green, 'options' => ['M' => 1], 'colour' => 'Green'],
        ];
        $list['song']['type'] = 'music';
        $products = [];
        foreach ($list as $key => $one) {
            $product = $products[$key] = Product::query()->create($one + ['slug' => Str::slug($one['name']), 'position' => count($products)]);
            DB::transaction(fn () => app(Stock::class)->record($product, 'opening'));
        }
        ProductQuestion::query()->create(['question' => 'Is this a real shop?', 'answer' => 'No. Everything here is an example.']);

        Setting::put(ShopFront::KEY, ['featured' => [$products['front-back']->id], 'banner' => null]);

        return $products;
    }

    /**
     * One order in each state that has a page of its own. They are made and paid like a buyer's.
     *
     * @param  array<string, Product>  $products
     * @return array<string, string> state => the order's address
     */
    private function orders(array $products): array
    {
        $parcels = app(Parcels::class);
        $buy = fn (string $who, array $what, bool $paid = true): ShopOrder => $this->buy($products, $who, $what, $paid);
        $arrived = function (ShopOrder $order) use ($parcels): ShopOrder {
            $parcels->sendRest($order, null);
            $parcels->move($order->shipments()->firstOrFail(), Shipment::DELIVERED, null, false, [], null);

            return $order->refresh();
        };
        $orders = [
            'open' => $buy('open', [['front-back', 'M', 2]], false),
            'paid' => $buy('paid', [['front-back', 'M', 1], ['guide', null, 1]]),
            'sent' => $buy('sent', [['blue', 'S', 1]]),
            'arrived' => $arrived($buy('arrived', [['front-back', 'S', 2]])),
            'returning' => $arrived($buy('returning', [['front-back', 'M', 1]])),
            'refunded' => $buy('refunded', [['blue', 'M', 1]]),
        ];
        $parcels->sendRest($orders['sent'], 'EXAMPLE-123');
        app(ShopCheckout::class)->markRefunded($orders['refunded'], null);
        $return = app(Returns::class)->ask($orders['returning'], null, [], ['reason' => 'mind', 'wish' => 'money', 'words' => 'Example words of a buyer.'], [], (string) Str::uuid());
        ProductReview::query()->create(['product_id' => $products['front-back']->id, 'order_id' => $orders['arrived']->id, 'email_hash' => app(CommentGuard::class)->emailHash('e2e-arrived@example.invalid'),
            'name' => 'Example Buyer', 'stars' => 4, 'text' => 'An example of a review.', 'status' => 'approved', 'decided_at' => now()]);

        return array_map(fn (ShopOrder $order) => $order->uuid, $orders) + ['return' => $return->uuid];
    }

    /**
     * @param  array<string, Product>  $products
     * @param  list<array{string, ?string, int}>  $what  product, size, how many
     */
    private function buy(array $products, string $who, array $what, bool $paid): ShopOrder
    {
        /** @var Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}> $lines */
        $lines = new Collection;
        foreach ($what as [$key, $size, $many]) {
            $lines->put($products[$key]->id.'-'.$size, ['product' => $products[$key]->refresh(), 'option' => $size, 'quantity' => $many, 'artwork' => null, 'later' => 0]);
        }
        $posted = $lines->contains(fn (array $line) => $line['product']->isPosted());
        $shop = app(ShopCheckout::class);
        $order = $shop->order($lines, 'USD', 'e2e-'.$who.'@example.invalid', $posted ? self::ADDRESS : null, 'e2e-'.$who);
        if ($paid) {
            $shop->markPaid($order, 'practice-'.$order->uuid);
        }

        return $order->refresh();
    }

    /** A shirt drawn here, through the same steps as a picture the owner uploads. */
    private function picture(User $owner, string $name, array $colour, bool $back): Media
    {
        $image = imagecreatetruecolor(1200, 1200);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 238, 236, 230));
        $cloth = (int) imagecolorallocate($image, ...$colour);
        imagefilledpolygon($image, [400, 190, 800, 190, 1090, 400, 970, 570, 850, 490, 850, 1050, 350, 1050, 350, 490, 230, 570, 110, 400], $cloth);
        imagefilledellipse($image, 600, 190, 230, $back ? 50 : 150, (int) imagecolorallocate($image, 238, 236, 230));
        $print = (int) imagecolorallocate($image, 245, 240, 220);
        $back ? imagefilledrectangle($image, 460, 420, 740, 800, $print) : imagefilledellipse($image, 600, 560, 280, 280, $print);
        $path = (string) tempnam(sys_get_temp_dir(), 'e2e');
        try {
            imagepng($image, $path);
            $media = app(MediaIngestor::class)->ingest(new UploadedFile($path, 'example.png', 'image/png', null, true), $owner, ['alt' => 'Example '.$name, 'credit' => 'Drawn by a test', 'license' => 'Test only']);
        } finally {
            @unlink($path);
        }
        $this->drawn[] = $media->uuid;

        return app(MediaPublisher::class)->approve($media->refresh(), $owner);
    }
}
