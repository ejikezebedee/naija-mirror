<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Supplier;
use App\Models\SupplierFile;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SuppliesOrders;
use Tests\TestCase;

/** Commerce milestone 12: a supplier's record, papers, bank details, own list, and what they really did. */
class ShopSupplierTest extends TestCase
{
    use RefreshDatabase, SuppliesOrders;

    private function pdf(string $name = 'contract.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
    }

    public function test_the_owner_writes_down_who_a_supplier_is_and_what_they_can_do(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner);
        $s = $this->supplier();
        $this->get(route('admin.shop.suppliers.edit', $s))->assertOk()->assertSee('Nothing to count yet.');
        $this->put(route('admin.shop.suppliers.update', $s), ['name' => 'Example Supplier', 'country' => 'NG', 'ships_to' => 'ng, gh', 'make_days' => '3', 'lead_days' => '4', 'week_pieces' => '100', 'quality_note' => 'Good seams', 'agreement' => 'signed',
            'agreement_on' => '2026-01-01', 'agreement_until' => '2027-01-01', 'checked' => '1', 'check_note' => 'I visited them', 'channel' => 'hand', 'paused' => '1', 'pause_note' => 'Holiday'])->assertSessionHasNoErrors();
        $s->refresh();
        $this->assertSame(['NG', ['NG', 'GH'], 'signed', 100, $owner->id, false], [$s->country, $s->ships_to, $s->agreement, $s->week_pieces, $s->checked_by, $s->isUsable()]);
        $this->get(route('admin.shop.suppliers.edit', $s))->assertOk()->assertSee('I visited them')->assertSee('NG, GH');
        $this->put(route('admin.shop.suppliers.update', $s), ['name' => 'Example Supplier'])->assertSessionHasNoErrors();
        $this->assertTrue($s->refresh()->isUsable());
        $this->assertNull($s->checked_at);
    }

    public function test_a_way_of_sending_that_is_not_connected_says_what_it_needs_and_cannot_be_chosen(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $this->get(route('admin.shop.suppliers.edit', $s))->assertSee('Closed. You need an account with such a company');
        foreach (['print_company', 'dropship', 'email', 'nonsense'] as $channel) {
            $this->from('/admin')->put(route('admin.shop.suppliers.update', $s), ['name' => $s->name, 'channel' => $channel])->assertSessionHasErrors('channel');
        }
        $this->assertSame('hand', $s->refresh()->channel);
        $this->from('/admin')->put(route('admin.shop.suppliers.update', $s), ['name' => $s->name, 'ships_to' => 'Nigeria'])->assertSessionHasErrors('ships_to.0');
    }

    public function test_costs_and_smallest_amounts_are_written_down_per_product(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $this->post(route('admin.shop.suppliers.product', $s), ['item' => $this->shirt->id.'|M', 'code' => 'A-1', 'available' => '9', 'cost' => '4,50', 'currency' => 'EUR', 'min_quantity' => '5', 'turn' => '1'])->assertSessionHasNoErrors();
        $p = SupplierProduct::query()->sole();
        $this->assertSame([450, 'EUR', 5, 1], [$p->cost_minor, $p->currency, $p->min_quantity, $p->turn]);
        $this->get(route('admin.shop.suppliers.edit', $s))->assertSee('€4.50');
        $this->from('/admin')->post(route('admin.shop.suppliers.product', $s), ['item' => $this->shirt->id.'|M', 'cost' => '-1', 'currency' => 'EUR'])->assertSessionHasErrors('cost');
    }

    public function test_their_own_list_changes_only_known_codes_and_never_the_shops_prices(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $p = SupplierProduct::query()->create(['supplier_id' => $s->id, 'product_id' => $this->shirt->id, 'option' => 'M', 'code' => 'A-1', 'available' => 1]);
        $send = fn (string $csv, string $currency = 'USD') => $this->from('/admin')->post(route('admin.shop.suppliers.list', $s), ['list' => UploadedFile::fake()->createWithContent('list.csv', $csv), 'currency' => $currency]);
        $send("Code;They have;Cost\na-1;40;4,75\nZ-9;3;1\n")->assertSessionHasNoErrors()->assertSessionHas('message', fn (string $m) => str_contains($m, '1 product changed') && str_contains($m, 'Z-9'));
        $this->assertSame([40, 475, 'USD'], [$p->refresh()->available, $p->cost_minor, $p->currency]);
        $send("Code,They have\nA-1,\n")->assertSessionHasNoErrors();
        $this->assertSame(40, $p->refresh()->available, 'an empty cell changes nothing');
        foreach (["Code,They have\nA-1,many\n", "Name,Cost\nx,1\n", "Code,Cost\nA-1,1\na-1,2\n", "Code,Cost\nA-1,4,75\n"] as $bad) {
            $send($bad)->assertSessionHasErrors('list');
        }
        $this->assertSame([40, 475], [$p->refresh()->available, $p->cost_minor]);
        $this->assertSame([1, 2000, 50], [SupplierProduct::query()->count(), $this->shirt->refresh()->price_minor, $this->shirt->options['M']]);
    }

    public function test_papers_are_kept_private_and_only_real_pdfs_and_pictures(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $this->post(route('admin.shop.suppliers.files.store', $s), ['file' => $this->pdf(), 'kind' => 'agreement', 'valid_until' => now()->subDay()->toDateString()])->assertSessionHasNoErrors();
        $file = SupplierFile::query()->sole();
        Storage::disk('local')->assertExists($file->path);
        $this->get(route('admin.shop.suppliers.edit', $s))->assertSee('contract.pdf')->assertSee('Ran out');
        $this->get(route('admin.shop.suppliers.files.show', [$s, $file->id]))->assertOk()->assertDownload('contract.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->from('/admin')->post(route('admin.shop.suppliers.files.store', $s), ['file' => UploadedFile::fake()->createWithContent('fake.pdf', '<html><script>x</script>'), 'kind' => 'other'])->assertSessionHasErrors('file');
        $this->get(route('admin.shop.suppliers.files.show', [$this->supplier('Other'), $file->id]))->assertNotFound();
        $this->signIn($this->staff(Role::ProductionManager))->get(route('admin.shop.suppliers.files.show', [$s, $file->id]))->assertForbidden();
        $this->signIn($this->staff(Role::Owner))->delete(route('admin.shop.suppliers.files.destroy', [$s, $file->id]))->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($file->path);
    }

    public function test_bank_details_are_encrypted_shown_on_request_and_the_look_is_logged(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $this->put(route('admin.shop.suppliers.bank', $s), ['bank' => 'Example Bank 000111'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('000111', (string) DB::table('suppliers')->value('bank'));
        $this->assertArrayNotHasKey('bank', $s->refresh()->toArray());
        $this->get(route('admin.shop.suppliers.edit', $s))->assertDontSee('000111');
        $this->followingRedirects()->post(route('admin.shop.suppliers.bank.show', $s))->assertOk()->assertSee('000111');
        $this->get(route('admin.shop.suppliers.edit', $s))->assertDontSee('000111');
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.supplier_bank_seen']);
        $this->assertSame(0, DB::table('audit_logs')->where('context', 'like', '%000111%')->count());
        $this->signIn($this->staff(Role::StoreManager))->get(route('admin.shop.suppliers.edit', $s))->assertOk()->assertDontSee('Bank details');
        $this->post(route('admin.shop.suppliers.bank.show', $s))->assertForbidden();
        $this->put(route('admin.shop.suppliers.bank', $s), ['bank' => 'x'])->assertForbidden();
    }

    public function test_what_they_did_is_counted_from_real_records_only(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $one = $this->sent($s);
        $this->step($one, 'confirm', ['expected_on' => now()->addDays(2)->toDateString()])->assertSessionHasNoErrors();
        $this->travel(4)->days();
        $this->step($one, 'arrived')->assertSessionHasNoErrors();
        $two = $this->sent($s);
        $this->step($two, 'refused', ['why' => 'No white shirts'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.suppliers.edit', $s))->assertOk()->assertSee('2 orders sent, 1 refused')->assertSee('on average 4 days')->assertSee('On time: 0 of 1')->assertDontSee('Quality checks:');
    }

    public function test_good_and_bad_pieces_and_what_waits_at_them_are_counted(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier('Example Supplier', ['week_pieces' => 2]);
        $o = $this->sent($s);
        $job = $this->jobs($o->order);
        $this->get(route('admin.shop.suppliers.edit', $s))->assertSee('3 pieces wait at them now.')->assertSee('That is more than they can make in a week (2).');
        $this->post(route('admin.shop.production.step', [$job, 'made']))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.check', $job), ['good' => 2, 'bad' => 1, 'note' => 'A hole'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.suppliers.edit', $s))->assertSee('2 good and 1 bad pieces (67% good)')->assertDontSee('wait at them now');
    }

    public function test_the_page_works_before_the_database_change(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_26_002001_suppliers_and_production.php'])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('supply_events'));
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->get(route('admin.shop.suppliers.edit', $s))->assertOk()->assertDontSee('Papers');
        $this->put(route('admin.shop.suppliers.update', $s), ['name' => 'Renamed Example'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.suppliers.product', $s), ['item' => $this->shirt->id.'|M', 'code' => 'A-1'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.order', $this->paidOrder()))->assertOk();
        $this->get(route('admin.shop.suppliers'))->assertOk();
        $this->get(route('admin.shop.supplier-orders'))->assertNotFound();
        $this->get(route('admin.shop.production'))->assertNotFound();
        $this->artisan('shop:supply-late')->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        $this->assertSame('Renamed Example', Supplier::query()->sole()->name);
    }

    public function test_a_list_is_refused_when_two_codes_differ_only_in_capital_letters(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        foreach (['M' => 'AB-1', 'L' => 'ab-1'] as $size => $code) {
            SupplierProduct::query()->create(['supplier_id' => $s->id, 'product_id' => $this->shirt->id, 'option' => $size, 'code' => $code, 'available' => 1]);
        }
        $send = fn () => $this->from('/admin')->post(route('admin.shop.suppliers.list', $s), ['list' => UploadedFile::fake()->createWithContent('list.csv', "Code,They have\nAB-1,40\n"), 'currency' => 'USD']);
        $send()->assertSessionHasErrors('list');
        $this->assertSame([1, 1], SupplierProduct::query()->pluck('available')->all());
        SupplierProduct::query()->update(['code' => 'AB-1']);
        $send()->assertSessionHasNoErrors();
        $this->assertSame([40, 40], SupplierProduct::query()->pluck('available')->all(), 'one code for two sizes is fine');
    }
}
