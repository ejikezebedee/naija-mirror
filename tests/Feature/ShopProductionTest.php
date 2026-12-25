<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ProductionJob;
use App\Models\QualityCheck;
use App\Models\Setting;
use App\Models\SupplierFile;
use App\Models\SupplierOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\SuppliesOrders;
use Tests\TestCase;

/** Commerce milestone 12: production jobs, the sheet, the files for the printer, quality checks and making again. */
class ShopProductionTest extends TestCase
{
    use RefreshDatabase, SuppliesOrders;

    private function move(ProductionJob $job, string $to, array $with = []): TestResponse
    {
        return $this->from(route('admin.shop.production.show', $job))->post(route('admin.shop.production.step', [$job, $to]), $with);
    }

    private function check(ProductionJob $job, int $good, int $bad, array $with = []): TestResponse
    {
        return $this->from(route('admin.shop.production.show', $job))->post(route('admin.shop.production.check', $job), $with + ['good' => $good, 'bad' => $bad, 'note' => $bad ? 'Crooked print' : null]);
    }

    public function test_an_order_gets_one_job_per_line_and_maker_and_never_twice(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $this->put(route('admin.shop.making.save', $this->shirt), ['method' => 'dtf', 'blank' => 'Heavy cotton', 'neck_label' => 'Woven', 'packaging' => 'Paper bag', 'note' => 'Press 15 seconds'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.making', $this->shirt))->assertOk()->assertSee('Heavy cotton');
        $s = $this->supplier();
        $order = $this->paidOrder(['M' => 3]);
        $this->split($order, [$order->items()->value('id') => [$s, 2]])->assertSessionHasNoErrors();
        $this->jobs($order);
        $this->jobs($order);
        $jobs = ProductionJob::query()->orderBy('id')->get();
        $this->assertSame([[2, $s->id], [1, null]], $jobs->map(fn ($j) => [$j->quantity, $j->supplier_id])->all());
        $this->assertSame(['dtf', 'Heavy cotton', 'White', 'Woven', 'Paper bag'], array_values($jobs[1]->only(['method', 'blank', 'colour', 'neck_label', 'packaging'])));
        $this->get(route('admin.shop.production.sheet', $jobs[1]))->assertOk()->assertSee('Film transfer (DTF)')->assertSee('EX-M')->assertDontSee('Ada Example')->assertDontSee('buyer@example.com');
        $this->get(route('admin.shop.production'))->assertOk()->assertSee('J-'.$jobs[0]->id);
        $this->step(SupplierOrder::query()->sole(), 'cancel');
        $this->assertSame('cancelled', $jobs[0]->refresh()->status, 'a job ends with its supplier order');
    }

    public function test_a_customers_design_reaches_the_printer_and_nobody_else(): void
    {
        $order = $this->designed();
        $this->signIn($this->staff(Role::ProductionManager));
        $this->get(route('admin.shop.production'))->assertOk();
        $job = $this->jobs($order);
        $this->get(route('admin.shop.production.sheet', $job))->assertOk()->assertSee('60 × 80 mm');
        foreach (['png' => 'image/png', 'pdf' => 'application/pdf', 'svg' => 'image/svg+xml'] as $type => $mime) {
            $this->get(route('admin.shop.production.file', [$job, 'front', $type]))->assertOk()->assertHeader('Content-Type', $mime);
        }
        $this->get(route('admin.shop.production.file', [$job, 'front', 'picture']))->assertOk();
        $this->get(route('admin.shop.production.file', [$job, 'back', 'png']))->assertNotFound();
        $this->signIn($this->staff(Role::CustomerSupport))->get(route('admin.shop.production.file', [$job, 'front', 'png']))->assertForbidden();
        $item = $order->items()->value('id');
        $this->get(route('admin.shop.order.design', [$order, $item, 'front', 'picture']))->assertOk();
        $this->get(route('admin.shop.order.design', [$order, $item, 'front', 'png']))->assertForbidden();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order.design', [$order, $item, 'front', 'png']))->assertOk();
        $order->update(['status' => 'refunded']);
        $this->get(route('admin.shop.production.file', [$job, 'front', 'png']))->assertNotFound();
        $this->move($job, 'making')->assertSessionHasErrors('job');
    }

    public function test_a_changed_or_missing_print_file_stops_the_job(): void
    {
        $order = $this->designed();
        $this->signIn($this->staff(Role::Owner));
        $job = $this->jobs($order);
        Storage::disk('local')->delete($job->artwork->printPath('front', 'png'));
        $this->move($job, 'making')->assertSessionHasErrors('job');
        $this->assertSame('waiting', $job->refresh()->status);
    }

    public function test_from_waiting_to_checked_with_photos_and_bad_pieces_made_again(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $order = $this->paidOrder(['M' => 3]);
        $job = $this->jobs($order);
        $this->check($job, 3, 0)->assertConflict();
        $this->move($job, 'making')->assertSessionHasNoErrors();
        $this->move($job, 'made')->assertSessionHasNoErrors();
        $this->get(route('admin.shop.production.show', $job))->assertOk()->assertSee('Check it');
        $this->check($job, 1, 1)->assertSessionHasErrors('good');
        $this->check($job, 1, 2, ['note' => ''])->assertSessionHasErrors('note');
        $this->check($job, 1, 2, ['photos' => [UploadedFile::fake()->createWithContent('x.jpg', 'no picture')]])->assertSessionHasErrors('photos');
        $this->check($job, 1, 2, ['photos' => [UploadedFile::fake()->image('phone.jpg', 2000, 900)]])->assertSessionHasNoErrors();
        $photo = SupplierFile::query()->sole();
        $this->assertSame(1600, getimagesize(Storage::disk('local')->path($photo->path))[0]);
        $this->get(route('admin.shop.production.photo', [$job, $photo->id]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(route('admin.shop.production.show', $job))->assertOk()->assertSee('1 good, 2 bad')->assertSee('Crooked print');
        $again = fn (int $n) => $this->from('/admin')->post(route('admin.shop.production.again', $job), ['quantity' => $n, 'reason' => 'Crooked']);
        $again(3)->assertSessionHasErrors('quantity');
        $again(2)->assertSessionHasNoErrors();
        $again(1)->assertSessionHasErrors('quantity');
        $new = ProductionJob::query()->where('kind', 'again')->sole();
        $this->assertSame([$job->id, 2, 'Crooked', 'waiting'], [$new->again_of, $new->quantity, $new->reason, $new->status]);
        $this->move($new, 'made')->assertSessionHasNoErrors();
        $this->check($new, 2, 0)->assertSessionHasNoErrors();
        $this->get(route('admin.shop.order.supply', $order))->assertSee('3 of 3 good');
        $this->get(route('admin.shop.production'))->assertSee('3 good, 2 bad (40% bad)');
        $this->jobs($order);
        $this->assertSame(2, ProductionJob::query()->count(), 'pieces made again are not counted as missing');
    }

    public function test_a_job_that_went_wrong_can_be_made_again_whole(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $job = $this->jobs($this->paidOrder(['M' => 2]));
        $this->move($job, 'making');
        $this->move($job, 'failed')->assertSessionHasErrors('why');
        $this->move($job, 'failed', ['why' => 'Machine stopped'])->assertSessionHasNoErrors();
        $this->assertSame(2, $job->refresh()->toRepeat());
        $this->get(route('admin.shop.production.show', $job))->assertSee('Make the bad ones again')->assertSee('Machine stopped');
    }

    public function test_a_check_is_never_changed(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $job = $this->jobs($this->paidOrder(['M' => 1]));
        $this->move($job, 'made');
        $this->check($job, 1, 0);
        $this->expectException(\LogicException::class);
        QualityCheck::query()->sole()->update(['good' => 0]);
    }

    public function test_a_sample_belongs_to_no_order_and_changes_no_stock(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $data = ['form' => (string) Str::uuid(), 'item' => $this->shirt->id.'|L', 'quantity' => 1, 'positions' => 'Chest, left'];
        $this->post(route('admin.shop.production.sample'), $data)->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.sample'), $data)->assertSessionHasNoErrors();
        $job = ProductionJob::query()->sole();
        $this->assertSame(['sample', null, 'L'], [$job->kind, $job->order_id, $job->option]);
        $this->get(route('admin.shop.production.show', $job))->assertOk()->assertSee('Chest, left');
        $this->assertSame(50, $this->shirt->refresh()->options['L']);
    }

    public function test_the_ready_by_day_alerts_once_and_only_buyers_of_goods_see_costs(): void
    {
        $maker = $this->staff(Role::ProductionManager);
        $this->signIn($this->staff(Role::Owner));
        $job = $this->jobs($this->paidOrder(['M' => 1]));
        $this->put(route('admin.shop.production.cost', $job), ['cost' => '3.20', 'currency' => 'USD'])->assertSessionHasNoErrors();
        $this->signIn($maker)->put(route('admin.shop.production.update', $job), ['due_on' => now()->addDay()->toDateString(), 'method' => 'screen', 'colour' => 'Green'])->assertSessionHasNoErrors();
        $this->assertSame([320, 'screen', 'Green'], [$job->refresh()->cost_minor, $job->method, $job->colour]);
        $this->get(route('admin.shop.production.show', $job))->assertOk()->assertDontSee('3.20')->assertDontSee('What it cost you');
        $this->assertStringNotContainsString('3.20', $this->get(route('admin.shop.production.csv'))->assertOk()->streamedContent());
        $this->put(route('admin.shop.production.cost', $job), ['cost' => '1', 'currency' => 'USD'])->assertForbidden();
        $this->travel(3)->days();
        $this->artisan('shop:supply-late');
        $this->artisan('shop:supply-late');
        $this->assertSame(1, $maker->notifications()->where('data', 'like', '%is late%')->count());
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.production', ['show' => 'late']))->assertSee($job->number());
        $this->assertStringContainsString('3.20', $this->get(route('admin.shop.production.csv'))->streamedContent());
        Setting::put('shop.switch.supply', false);
        $this->post(route('admin.shop.production.step', [$job, 'making']))->assertNotFound();
    }

    public function test_a_remake_at_a_supplier_waits_for_approval_of_its_own_supplier_order(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $s = $this->supplier();
        $o = $this->sent($s);
        $job = $this->jobs($o->order);
        $this->move($job, 'made')->assertSessionHasNoErrors();
        $this->check($job, 1, 2)->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::ProductionManager))->from('/admin')->post(route('admin.shop.production.again', $job), ['quantity' => 2, 'reason' => 'Crooked'])->assertSessionHasNoErrors();
        $new = ProductionJob::query()->where('kind', 'again')->sole();
        $draft = SupplierOrder::query()->latest('id')->firstOrFail();
        $this->assertNotSame($o->id, $draft->id);
        $this->assertSame(['draft', $draft->id, 2], [$draft->status, $new->supplier_order_id, $draft->lines()->sole()->quantity]);
        $this->assertNull($draft->lines()->sole()->unit_minor, 'no cost is invented');
        $this->move($new, 'making')->assertSessionHasErrors('job');
        $this->signIn($this->staff(Role::Owner));
        $this->assertSame(0, $draft->earned(), 'the buyer pays once');
        $this->costs($draft, '1')->assertSessionHasNoErrors();
        $this->step($draft, 'approve')->assertSessionHasErrors('sure');
        $this->costs($draft, '0')->assertSessionHasNoErrors();
        $this->step($draft, 'approve')->assertSessionHasNoErrors();
        $this->move($new, 'making')->assertSessionHasErrors('job');
        $this->step($draft, 'send')->assertSessionHasNoErrors();
        $this->move($new, 'making')->assertSessionHasNoErrors();
    }

    public function test_a_remake_takes_no_pieces_of_the_order_and_can_be_dropped(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $order = $this->paidOrder(['M' => 5]);
        $m = $order->items()->value('id');
        $s = $this->supplier();
        $this->split($order, [$m => [$s, 2]])->assertSessionHasNoErrors();
        $o = SupplierOrder::query()->sole();
        $this->costs($o);
        $this->step($o, 'approve');
        $this->step($o, 'send')->assertSessionHasNoErrors();
        $this->jobs($order);
        $job = ProductionJob::query()->where('supplier_id', $s->id)->sole();
        $this->move(ProductionJob::query()->whereNull('supplier_id')->sole(), 'cancelled')->assertSessionHasNoErrors();
        $this->move($job, 'made');
        $this->check($job, 0, 2)->assertSessionHasNoErrors();
        $this->from('/admin')->post(route('admin.shop.production.again', $job), ['quantity' => 2, 'reason' => 'Crooked'])->assertSessionHasNoErrors();
        $draft = SupplierOrder::query()->latest('id')->firstOrFail();
        $this->split($order, [$m => [$this->supplier('Second'), 4]])->assertSessionHasErrors('lines');
        $this->split($order, [$m => [$this->supplier('Third'), 3]])->assertSessionHasNoErrors();
        $this->assertSame(0, $job->refresh()->toRepeat());
        $this->delete(route('admin.shop.supplier-orders.unline', [$draft, $draft->lines()->value('id')]))->assertSessionHasNoErrors();
        $this->assertSame([2, 'cancelled'], [$job->fresh()->toRepeat(), ProductionJob::query()->where('kind', 'again')->sole()->status]);
        $this->step($o, 'refused', ['why' => 'No more fabric'])->assertSessionHasNoErrors();
        $this->from('/admin')->post(route('admin.shop.production.again', $job), ['quantity' => 1, 'reason' => 'Crooked'])->assertSessionHasErrors('quantity');
    }

    public function test_what_was_approved_is_not_changed_on_the_job_afterwards(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $order = $this->paidOrder(['M' => 1]);
        $this->split($order, [$order->items()->value('id') => [$this->supplier(), 1]]);
        $o = SupplierOrder::query()->sole();
        $job = $this->jobs($order);
        $change = fn (array $with) => $this->from('/admin')->put(route('admin.shop.production.update', $job), $with);
        $change(['method' => 'dtf', 'blank' => 'Cotton', 'note' => 'Press'])->assertSessionHasNoErrors();
        $this->costs($o);
        $this->step($o, 'approve')->assertSessionHasNoErrors();
        foreach (['method' => 'embroidery', 'blank' => 'Silk', 'note' => 'Gold thread', 'packaging' => 'Box'] as $field => $value) {
            $change([$field => $value])->assertSessionHasErrors('job');
        }
        $change(['due_on' => now()->addWeek()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(['dtf', 'Cotton', 'Press'], array_values($job->refresh()->only(['method', 'blank', 'note'])));
        $this->assertNotNull($job->due_on);
        $this->get(route('admin.shop.production.show', $job))->assertOk()->assertDontSee('name="method"', false);
        $this->signIn($this->staff(Role::ProductionManager));
        $this->move($job, 'cancelled')->assertSessionHasNoErrors();
        $this->from('/admin')->post(route('admin.shop.order.production', $order), ['items' => $order->items()->pluck('id')->all()])->assertSessionHasErrors('items');
        $this->signIn($this->staff(Role::Owner))->step($o, 'reopen')->assertSessionHasNoErrors();
        $this->jobs($order);
        $job = ProductionJob::query()->latest('id')->firstOrFail();
        $change(['method' => 'screen'])->assertSessionHasNoErrors();
    }

    public function test_the_database_refuses_the_same_sample_form_twice(): void
    {
        $about = ['kind' => 'sample', 'name' => 'Example', 'quantity' => 1, 'form' => (string) Str::uuid()];
        ProductionJob::query()->create($about);
        ProductionJob::query()->create(['form' => null] + $about);
        ProductionJob::query()->create(['form' => null] + $about);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        ProductionJob::query()->create($about);
    }
}
