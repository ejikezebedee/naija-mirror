<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\User;
use App\Services\Shop\ShopCheckout;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * SIMULATION. A pretend Paystack that remembers its payments and refunds, in the shape of Paystack's published samples
 * (github.com/PaystackOSS/doc-code-snippets, read 2026-12-25). It proves our side, not that real money moves. Whether the
 * real Paystack refuses a repeated refund number and finds a refund by it is not proven, so $refundList can also behave badly.
 */
trait FakePaystackShop
{
    /** @var array<string, array<string, mixed>> payments by reference */
    protected array $payments = [];

    /** @var array<string, array<string, mixed>> refunds by our reference */
    protected array $refunds = [];

    /** @var array<int, array<string, mixed>> disputes by payment number */
    protected array $disputes = [];

    /** @var list<string> everything that was sent, also when its answer got lost */
    protected array $messages = [];

    protected bool $down = false;

    protected ?int $refuseRefunds = null;

    /** Paystack takes the refund, and its answer is lost on the way. */
    protected bool $loseRefundAnswer = false;

    protected string $newRefundIs = 'pending';

    /** How the list of refunds answers: 'works', 'empty', 'everything' (it ignores what was asked), 'bare' (it names no numbers). */
    protected string $refundList = 'works';

    /** How the list of payments answers: 'works', 'one page' (it gives the first page again and again), 'everything' (it ignores status and day). */
    protected string $paymentList = 'works';

    protected function fakePaystack(): void
    {
        Mail::fake();
        Storage::fake('local');
        Storage::disk('local')->put('shop-files/a/song.mp3', 'MUSIC');
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example', 'membership.paystack.webhook_secret' => null]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $this->messages[] = $request->method().' '.$path;
            $ok = fn (array $data) => Http::response(['status' => true, 'data' => $data]);
            $no = fn (int $status) => Http::response(['status' => false], $status);

            return match (true) {
                $this->down => $no(500),
                $path === '/transaction/initialize' => $ok(['authorization_url' => 'https://checkout.paystack.com/'.$request['reference'], 'reference' => $request['reference']]),
                str_starts_with($path, '/transaction/verify/') => isset($this->payments[basename($path)]) ? $ok($this->payments[basename($path)]) : $no(400),
                $path === '/transaction' => $ok($this->listPayments($request)),
                $path === '/refund' && $request->method() === 'POST' => $this->takeRefund($request, $ok, $no),
                $path === '/refund' => $ok($this->listRefunds($request)),
                str_starts_with($path, '/refund/') => ($found = collect($this->refunds)->firstWhere('id', (int) basename($path))) ? $ok($found) : $no(404),
                str_starts_with($path, '/dispute/transaction/') => isset($this->disputes[(int) basename($path)]) ? $ok($this->disputes[(int) basename($path)]) : $no(404),
                default => $no(404),
            };
        });
    }

    /** Newest first, 50 on a page. @return list<array<string, mixed>> */
    private function listPayments(Request $request): array
    {
        $asked = $request->data();
        $all = collect($this->payments)->reverse()->when($this->paymentList !== 'everything', fn ($list) => $list->filter(fn (array $p) => $p['status'] === ($asked['status'] ?? $p['status']) && strtotime($p['paid_at'] ?? 'now') >= strtotime($asked['from'] ?? '2000-01-01')));

        return $all->forPage($this->paymentList === 'one page' ? 1 : (int) ($asked['page'] ?? 1), 50)->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function listRefunds(Request $request): array
    {
        $asked = $request->data();

        return match ($this->refundList) {
            'empty' => [],
            'everything' => array_values($this->refunds),
            default => collect($this->refunds)->filter(fn (array $r) => isset($asked['transaction']) ? (string) $r['transaction'] === (string) $asked['transaction'] : ($r['reference'] ?? null) === ($asked['reference'] ?? ''))
                ->map(fn (array $r) => $this->refundList === 'bare' ? array_diff_key($r, ['reference' => 1, 'merchant_note' => 1]) : $r)->values()->all(),
        };
    }

    private function takeRefund(Request $request, callable $ok, callable $no): mixed
    {
        if ($this->refuseRefunds !== null) {
            return $no($this->refuseRefunds);
        }
        if (isset($this->refunds[$request['reference']])) {
            return $no(409);
        }
        $refund = $this->refunds[$request['reference']] = ['id' => 3000 + count($this->refunds), 'reference' => $request['reference'], 'transaction' => $this->payments[$request['transaction']]['id'] ?? 1641, 'merchant_note' => $request['merchant_note'], 'createdAt' => now()->toIso8601ZuluString(), 'amount' => $request['amount'], 'currency' => $request['currency'], 'status' => $this->newRefundIs, 'domain' => 'test'];
        if ($this->loseRefundAnswer) {
            throw new ConnectionException('Timed out.');
        }

        return $ok(['transaction' => ['reference' => $request['transaction']]] + $refund);
    }

    protected function song(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Mirror song', 'slug' => 'mirror-song', 'type' => 'music', 'price_minor' => 300000, 'currency' => 'NGN',
            'file_path' => 'shop-files/a/song.mp3', 'file_name' => 'song.mp3', 'file_size' => 5, 'published' => true]);
    }

    /** An order for one song of ₦3,000, not paid yet. */
    protected function buys(?Product $product = null, string $email = 'ada@example.com'): ShopOrder
    {
        $this->post('/cart', ['product' => ($product ?? Product::query()->first() ?? $this->song())->id])->assertSessionHasNoErrors();
        $this->post('/cart/checkout', ['currency' => 'NGN', 'email' => $email, 'downloads' => \App\Support\DownloadWish::mark('en')])->assertSessionHasNoErrors();

        return ShopOrder::query()->latest('id')->firstOrFail();
    }

    protected function opens(ShopOrder $order): TestResponse
    {
        return $this->get('/shop/pay/'.$order->uuid);
    }

    /** @param  array<string, mixed>  $with */
    protected function atPaystack(ShopOrder $order, string $status = 'success', array $with = [], int $try = 1): string
    {
        $reference = 'nms-'.$order->uuid.($try === 1 ? '' : '-'.$try);
        $this->payments[$reference] = $with + ['id' => 9000 + $order->id * 10 + $try, 'domain' => 'test', 'reference' => $reference, 'status' => $status, 'amount' => $order->amount_minor, 'requested_amount' => $order->amount_minor,
            'currency' => $order->currency, 'channel' => 'card', 'fees' => 14500];

        return $reference;
    }

    protected function paidOrder(string $email = 'ada@example.com'): ShopOrder
    {
        $order = $this->buys(null, $email);
        $this->opens($order);
        $this->atPaystack($order);
        $this->assertTrue(app(ShopCheckout::class)->confirm($order));

        return $order->refresh();
    }

    /** @param  array<string, mixed>  $data */
    protected function notice(string $event, array $data): TestResponse
    {
        $body = (string) json_encode(['event' => $event, 'data' => $data]);

        return $this->call('POST', '/notices/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_example'), 'CONTENT_TYPE' => 'application/json'], $body);
    }

    protected function asked(string $method, string $path): int
    {
        return count(array_keys($this->messages, $method.' '.$path, true));
    }

    protected function owner(): User
    {
        return $this->staff(Role::Owner);
    }
}
