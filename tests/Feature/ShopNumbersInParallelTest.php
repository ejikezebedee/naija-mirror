<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Services\Shop\Finance\Ledger;
use App\Services\Shop\Finance\Seller;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Process\Process;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Several processes at the same moment give no invoice number twice, leave none out, and book nothing twice. Only on MariaDB, the live kind: SQLite in memory has one process. */
class ShopNumbersInParallelTest extends TestCase
{
    use KeepsBooks {
        KeepsBooks::setUp as private keepsBooks;
    }
    use RefreshDatabase;

    private static function here(): bool
    {
        return ($_ENV['DB_CONNECTION'] ?? '') === 'mariadb' && ($_ENV['DB_DATABASE'] ?? '') === 'naija_mirror_test';
    }

    protected function setUp(): void
    {
        // Before anything is set up: the database of the other tests stays as it is.
        if (! self::here()) {
            $this->markTestSkipped('Needs the MariaDB test database.');
        }
        $this->keepsBooks();
    }

    /** The other processes must see the rows, so nothing is wrapped in a transaction here. */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function tearDown(): void
    {
        if (self::here()) {
            // The rows stay, so the next test begins with new tables.
            RefreshDatabaseState::$migrated = false;
        }
        parent::tearDown();
    }

    /** @return list<array{made?: int, written?: int, failed: int}> what each of four processes did */
    private function race(string $what): array
    {
        $env = [];
        foreach (['APP_KEY', 'APP_URL', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'DB_DATABASE', 'SESSION_DRIVER', 'CACHE_STORE', 'MAIL_MAILER', 'QUEUE_CONNECTION'] as $name) {
            $env[$name] = $_ENV[$name] ?? getenv($name);
        }
        $at = (string) (microtime(true) + 6);
        $all = [];
        for ($i = 0; $i < 4; $i++) {
            $all[] = $one = new Process([PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Support/shop-books-worker.php'), base_path(), $what, $at], base_path(), ['APP_ENV' => 'testing'] + $env, null, 120);
            $one->start();
        }

        return array_map(function (Process $one): array {
            $one->wait();
            $this->assertSame(0, $one->getExitCode(), $one->getErrorOutput());

            return json_decode($one->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }, $all);
    }

    /** Several processes that make the lock inside their own transactions at the same moment block each other, and more than three tries can fail. */
    public function test_the_lock_of_the_books_is_there_before_anybody_waits_for_it(): void
    {
        DB::table('shop_book_months')->delete();
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen): void {
            $seen[] = str_starts_with($query->sql, 'insert') ? 'made' : (str_contains($query->sql, 'for update') ? 'waited' : 'looked');
        });
        Event::listen(TransactionBeginning::class, function () use (&$seen): void {
            $seen[] = 'began';
        });
        $this->assertSame('done', app(Ledger::class)->locked(fn (): string => 'done'));
        $this->assertSame(['looked', 'made', 'began', 'waited'], $seen);
        $seen = [];
        app(Ledger::class)->locked(fn (): string => 'done');
        $this->assertSame(['looked', 'began', 'waited'], $seen, 'the second time it is only looked up');
    }

    public function test_four_processes_at_once(): void
    {
        $this->assertSame(['mariadb', 'naija_mirror_test'], [DB::getDriverName(), DB::getDatabaseName()]);
        // The other processes have the real time.
        $this->travelBack();
        app(Seller::class)->save(['name' => 'Example Seller Ltd', 'street' => '1 Example Road', 'city' => 'Exampletown', 'country' => 'Exampleland', 'tax_number' => 'EX-TAX-1', 'no_tax_note' => 'Example wording.', 'confirmed' => '1'], $this->staff(Role::Owner));
        $this->bought(100, 500);
        for ($i = 0; $i < 30; $i++) {
            $order = $this->sold(['M' => 1], ['paid_at' => now()->addSecond()]);
            $try = $this->pay($order);
            if ($i % 3 === 0) {
                $this->refund($order, $try, 700);
                $this->refund($order, $try, 1300);
            }
        }
        sleep(2);
        $done = $this->race('papers');
        $this->assertSame([50, 0], [array_sum(array_column($done, 'made')), array_sum(array_column($done, 'failed'))]);
        $year = now()->year;
        $row = fn (string $prefix, int $last): array => array_map(fn (int $n) => $prefix.'-'.$year.'-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT), range(1, $last));
        $this->assertSame([...$row('CN', 20), ...$row('INV', 30)], DB::table('shop_documents')->whereNotNull('number')->orderBy('number')->pluck('number')->all());
        $this->assertSame(0, array_sum(array_column($this->race('books'), 'failed')));
        $this->assertSame(30, (int) DB::table('shop_cost_parts')->sum('quantity'));
        $this->assertSame(0, DB::table('shop_bookings')->whereNotNull('reverses_id')->count());
        $before = app(Ledger::class)->sums(null, null)['USD'];
        $this->assertSame([15000, 35000, -60000, 20000], [$before['goods'], $before['stock'], $before['sales'], $before['refunds']]);
        $this->book();
        $this->assertSame($before, app(Ledger::class)->sums(null, null)['USD'], 'one more time changes nothing');
    }
}
