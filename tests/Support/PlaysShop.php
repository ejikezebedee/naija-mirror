<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Mail\ReaderCode;
use App\Models\Product;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\User;
use App\Services\Shop\Finance\Ledger;
use App\Support\DownloadWish;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * SIMULATION. Whole stories of the shop, played through its real pages: every person has a browser of their own, the office
 * sets the shop up with its own forms, and the payment company reports by signed notices. Paystack, email and the clock are
 * pretended. Prices are examples, not the owner's.
 */
trait PlaysShop
{
    use FakePaystackShop;

    /** @var array<string, array<string, mixed>> what each browser keeps between its visits */
    private array $browsers = [];

    private ?string $browser = null;

    /** @var array<string, User> */
    private array $people = [];

    protected const SELLER = ['name' => 'Example Seller Ltd', 'street' => '1 Example Road', 'city' => 'Exampletown 12345', 'country' => 'Exampleland', 'tax_number' => 'EX-TAX-1', 'no_tax_note' => 'Example wording of an adviser.', 'confirmed' => '1'];

    protected const HOME = ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => 'Enugu', 'postcode' => '400001', 'phone' => '+234 800 000 0000'];

    /** On the live site every request starts with new objects; a test would keep the controller of the route, and what it remembers. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $answer = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $this->app['router']->current()?->flushController();

        return $answer;
    }

    /** The office opens the shop: delivery prices, who sells, where orders are reported, and refunds. */
    protected function opensShop(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00', 'UTC'));
        $this->fakePaystack();
        Storage::disk('local')->delete('shop-files/a/song.mp3');
        $this->office();
        $this->put(route('admin.shop.settings'), ['delivery' => ['home' => ['NGN' => '2000'], 'abroad' => ['NGN' => '9000']], 'notify' => 'office@example.org', 'terms' => 'Sent within a week.'])->assertSessionHasNoErrors();
        $this->put(route('admin.shop.seller.save'), self::SELLER)->assertSessionHasNoErrors();
        $this->switches(['refunds' => '1']);
    }

    /** @param  array<string, string>  $switches */
    protected function switches(array $switches): void
    {
        $this->office()->put(route('admin.shop.switches'), ['switches' => $switches])->assertSessionHasNoErrors();
    }

    /** Whose turn it is. Everybody has their own session, and only the office is signed in to the office. */
    protected function turn(string $browser): static
    {
        if ($this->browser !== $browser) {
            if ($this->browser !== null) {
                $this->browsers[$this->browser] = session()->all();
            }
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $this->withSession($this->browsers[$browser] ?? []);
            $this->browser = $browser;
        }

        return $this;
    }

    protected function buyer(string $name = 'ada'): static
    {
        return $this->turn('buyer '.$name);
    }

    protected function office(Role $role = Role::Owner): static
    {
        $this->turn('office '.$role->value);

        return $this->signIn($this->person($role));
    }

    protected function person(Role $role): User
    {
        return $this->people[$role->value] ??= $this->staff($role);
    }

    /** The way in with the emailed code. */
    protected function signsIn(string $email = 'ada@example.com'): void
    {
        $this->travel(61)->seconds();
        $this->post('/reader/code', ['address' => $email])->assertSessionHasNoErrors();
        $this->post('/reader/verify', ['code' => Mail::sent(ReaderCode::class)->last()->code])->assertSessionHasNoErrors();
        $this->assertNotNull(session('reader_hash'));
    }

    /** The office puts a shirt on sale, ₦9,000 unless said otherwise. */
    protected function sellsShirt(string $sizes = "M: 5\nL: 5", array $with = []): Product
    {
        $this->office()->post(route('admin.shop.store'), $with + ['name' => 'Example shirt', 'type' => 'clothing', 'prices' => ['NGN' => '9000'], 'sizes' => $sizes, 'published' => '1'])->assertSessionHasNoErrors();

        return Product::query()->latest('id')->firstOrFail();
    }

    /** The office uploads a book and puts it on sale, ₦3,000. */
    protected function sellsBook(string $content = '%PDF-1.4 first'): Product
    {
        $this->office()->post(route('admin.shop.store'), ['name' => 'Example book', 'type' => 'digital', 'prices' => ['NGN' => '3000'], 'file_token' => $this->uploads('book.pdf', $content), 'published' => '1'])->assertSessionHasNoErrors();

        return Product::query()->latest('id')->firstOrFail();
    }

    protected function uploads(string $name, string $content): string
    {
        return $this->office()->post(route('admin.shop.file'), ['upload_id' => (string) Str::uuid(), 'index' => 0, 'total' => 1, 'size' => strlen($content), 'name' => $name,
            'chunk' => UploadedFile::fake()->createWithContent('part', $content)], ['Accept' => 'application/json'])->assertOk()->json('token');
    }

    /** The office writes down what its printer can do, and ₦1,000 for a printed side. A small area keeps the test quick. */
    protected function opensStudio(Product $shirt): void
    {
        $this->office()->put(route('admin.shop.studio', $shirt), ['areas' => ['front' => ['w' => '60', 'h' => '80', 'safe' => '2'], 'back' => ['w' => '', 'h' => '', 'safe' => '']],
            'min_dpi' => '150', 'min_text' => '2', 'min_line' => '0.2', 'shirt' => '#ffffff', 'extra' => ['NGN' => '1000']])->assertSessionHasNoErrors();
    }

    /** The buyer draws a word on the front in the studio. */
    protected function draws(Product $shirt, string $word = 'Naija', array $with = []): string
    {
        $text = $with + ['id' => 'a', 'type' => 'text', 'x' => 30, 'y' => 40, 'text' => $word, 'font' => 'serif', 'size' => 8, 'colour' => '#0a5a28'];

        return $this->postJson('/studio/designs', ['product' => $shirt->slug, 'name' => 'My design', 'content' => ['sides' => ['front' => [$text]]]])->assertCreated()->json('id');
    }

    /** The buyer looks at the finished picture and says yes to it. */
    protected function approves(string $design): string
    {
        return $this->postJson("/studio/designs/{$design}/approve", ['revision' => 1, 'rights' => true])->assertCreated()->json('artwork');
    }

    protected function puts(Product $product, ?string $size = null, int $pieces = 1, array $with = []): TestResponse
    {
        return $this->from('/shop/'.$product->slug)->post('/cart', $with + ['product' => $product->id, 'option' => $size, 'quantity' => $pieces]);
    }

    /** The form of the cart page. */
    protected function orders(array $with = []): TestResponse
    {
        return $this->from('/cart')->post('/cart/checkout', $with + ['currency' => 'NGN', 'email' => 'ada@example.com', 'downloads' => DownloadWish::mark('en')] + self::HOME);
    }

    /** Puts it into the cart and orders. The buyer is on the page of the order then, and paid nothing yet. */
    protected function buysNow(Product $product, ?string $size = null, int $pieces = 1, array $with = []): ShopOrder
    {
        $this->puts($product, $size, $pieces)->assertSessionHasNoErrors();
        $this->orders($with)->assertSessionHasNoErrors();
        $order = ShopOrder::query()->latest('id')->firstOrFail();
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee(route('shop.pay', $order->uuid));

        return $order;
    }

    /** The buyer pays on Paystack's page, Paystack reports it, and the buyer comes back. */
    protected function pays(ShopOrder $order, int $try = 1): ShopOrder
    {
        $this->opens($order)->assertRedirectContains('https://checkout.paystack.com/');

        return $this->paysThere($order, $try);
    }

    /** The same on a payment page that is open already. */
    protected function paysThere(ShopOrder $order, int $try = 1): ShopOrder
    {
        $reference = $this->atPaystack($order, 'success', [], $try);
        $this->notice('charge.success', ['reference' => $reference])->assertOk();
        $this->get('/shop/paid/'.$order->uuid)->assertRedirect('/shop/order/'.$order->uuid)->assertSessionMissing('payment');

        return $order->refresh();
    }

    /** The buyer opened the payment page and went away without paying. Paystack calls such a payment abandoned. */
    protected function leaves(ShopOrder $order, int $try = 1): void
    {
        $this->opens($order)->assertRedirectContains('https://checkout.paystack.com/');
        $this->atPaystack($order, 'abandoned', ['fees' => null], $try);
    }

    /** What the server does by itself every hour. */
    protected function hour(): void
    {
        $this->travel(1)->hours();
        foreach (['shop:reconcile', 'shop:files', 'shop:books', 'shop:papers'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }
        $this->assertBooksAgree();
    }

    /** What it does by itself every night. */
    protected function night(): void
    {
        $this->travel(1)->days();
        foreach ([['shop:reconcile', ['--all' => true]], ['shop:marketing', []], ['shop:books', ['--all' => true]], ['shop:papers', []], ['shop:supply-late', []]] as [$command, $with]) {
            $this->artisan($command, $with)->assertSuccessful();
        }
        $this->assertBooksAgree();
    }

    protected function assertBooksAgree(): void
    {
        $this->assertSame([], app(Ledger::class)->problems(), 'both sides of every booking are the same');
    }

    /** @return array<string, int> what the books say, without the empty accounts; income and debts are below zero, as in any books */
    protected function books(string $currency = 'NGN'): array
    {
        $sums = array_filter(app(Ledger::class)->sums(null, null)[$currency] ?? []);
        ksort($sums);

        return $sums;
    }

    /** @return list<string> the kinds of the papers of an order, oldest first */
    protected function papers(ShopOrder $order): array
    {
        return ShopDocument::query()->where('order_id', $order->id)->orderBy('id')->pluck('kind')->all();
    }

    protected function left(Product $product, string $size = 'M'): int
    {
        return (int) $product->refresh()->options[$size];
    }

    /** The office gives money back at Paystack, and Paystack reports that it is done. */
    protected function refunds(ShopOrder $order, ?string $amount = null, array $with = []): ShopRefund
    {
        $this->office()->post(route('admin.shop.refunds.ask', $order), $with + ['amount' => $amount, 'reason' => 'Example reason.', 'key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.refunds.send', ShopRefund::query()->latest('id')->firstOrFail()))->assertSessionHasNoErrors();

        return $this->refundArrives();
    }

    protected function refundArrives(): ShopRefund
    {
        $refund = ShopRefund::query()->latest('id')->firstOrFail();
        $at = 'nmr-'.$refund->uuid;
        $this->assertArrayHasKey($at, $this->refunds, 'Paystack was asked for this refund');
        $this->refunds[$at]['status'] = 'processed';
        $this->notice('refund.processed', ['transaction_reference' => $refund->attempt->reference, 'amount' => $refund->amount_minor])->assertOk();

        return $refund->refresh();
    }

    /** @param  class-string<\Illuminate\Mail\Mailable>  $mail */
    protected function assertMails(int $many, string $mail, ?string $to = null): void
    {
        $sent = Mail::sent($mail, fn ($one) => $to === null || $one->hasTo($to));
        $this->assertCount($many, $sent, class_basename($mail).' to '.($to ?? 'anybody'));
    }
}
