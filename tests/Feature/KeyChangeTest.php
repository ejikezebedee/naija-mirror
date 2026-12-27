<?php

namespace Tests\Feature;

use App\Models\NewsletterSubscriber;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;
use Tests\Support\FakePaystackShop;
use Tests\TestCase;

/** What docs/commerce/KEYS.md says happens when APP_KEY changes. SIMULATION: example keys and a pretend Paystack. */
class KeyChangeTest extends TestCase
{
    use FakePaystackShop, RefreshDatabase;

    private const NEW = 'base64:AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=';

    private ShopOrder $order;

    private string $link;

    private string $old;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
        $this->order = $this->paidOrder('ada@example.com');
        $this->link = URL::signedRoute('shop.back.stop', ['person' => 'example']);
        $this->old = (string) config('app.key');
    }

    /** @param  list<string>  $previous */
    private function newKey(array $previous, ?string $hashKey = null): void
    {
        config(['app.key' => self::NEW, 'app.previous_keys' => $previous, 'comments.hash_key' => $hashKey]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    private function isFound(): bool
    {
        return ShopOrder::query()->where('email_hash', app(CommentGuard::class)->emailHash('ada@example.com'))->exists();
    }

    private function linkWorks(): bool
    {
        return URL::hasValidSignature(Request::create($this->link));
    }

    public function test_without_the_old_key_nothing_can_be_read(): void
    {
        $this->assertTrue($this->isFound() && $this->linkWorks());
        $this->newKey([]);
        $this->assertFalse($this->isFound());
        $this->assertFalse($this->linkWorks());
        $this->assertSame(1, Artisan::call('shop:after-restore'));
        $this->expectException(DecryptException::class);
        ShopOrder::query()->sole()->email;
    }

    public function test_with_the_old_key_kept_data_and_links_work_but_people_are_not_recognised(): void
    {
        $this->newKey([$this->old]);
        $this->assertSame('ada@example.com', ShopOrder::query()->sole()->email);
        $this->assertTrue($this->linkWorks());
        $this->assertFalse($this->isFound(), 'the codes of addresses are made with the new key');
    }

    public function test_the_saved_code_for_addresses_keeps_people_recognised(): void
    {
        $newsletter = NewsletterSubscriber::hashEmail('ada@example.com');
        // The value the line in KEYS.md prints.
        $this->newKey([$this->old], hash_hmac('sha256', 'reader-comments', $this->old));
        $this->assertTrue($this->isFound());
        $this->assertNotSame($newsletter, NewsletterSubscriber::hashEmail('ada@example.com'), 'the list of people who left the newsletter has its own code, and that changes');
    }

    public function test_the_live_site_is_handed_these_settings(): void
    {
        $compose = (string) file_get_contents(base_path('deploy/docker-compose.yml'));
        foreach (['APP_PREVIOUS_KEYS', 'COMMENTS_HASH_KEY', 'PAYSTACK_SECRET_KEY', 'PAYSTACK_WEBHOOK_SECRET', 'MAIL_PASSWORD'] as $name) {
            $this->assertStringContainsString("    {$name}: \${{$name}:-}\n", str_replace("\r\n", "\n", $compose), $name);
        }
    }
}
