<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/** A mail server repeats the address it refused, and a database error repeats the values. Neither belongs in the log. */
class LogWithoutAddressesTest extends TestCase
{
    #[TestWith(['single'])]
    #[TestWith(['daily'])]
    #[TestWith(['stderr'])]
    #[TestWith(['security'])]
    public function test_no_email_address_reaches_the_log_whatever_wrote_it(string $channel): void
    {
        $file = sys_get_temp_dir().'/log-'.bin2hex(random_bytes(6)); // a daily log puts the day behind it
        config(['logging.channels.'.$channel.'.path' => $file, 'logging.channels.'.$channel.'.with.stream' => $file, 'logging.default' => 'stack', 'logging.channels.stack.channels' => [$channel]]);
        Log::forgetChannel($channel);
        Log::forgetChannel('stack');
        $deep = new RuntimeException('550 <Ada.Obi+shop@mail.example.com> is unknown');
        report(new RuntimeException('Could not send to "ada.obi@example.com"', 0, $deep));
        Log::error('Wrong address: {who}', ['who' => 'zoë@example.org', 'link' => 'https://shop.example/x?to=eve%40example.net', 'order' => 'NM-1024']);

        $written = collect((array) glob($file.'*'))->map(fn ($one) => (string) file_get_contents((string) $one))->join('');
        foreach ((array) glob($file.'*') as $one) {
            @unlink((string) $one);
        }
        $this->assertDoesNotMatchRegularExpression('/obi|zo.{1,2}@|eve|example\.(com|org|net)/i', (string) preg_replace('/\S*LogWithoutAddressesTest\S*/', '', $written));
        foreach (['Could not send to', '550', 'is unknown', '[address]', 'NM-1024', 'RuntimeException', 'LogWithoutAddressesTest.php'] as $kept) {
            $this->assertStringContainsString($kept, $written, 'what helps to find the fault stays');
        }
    }
}
