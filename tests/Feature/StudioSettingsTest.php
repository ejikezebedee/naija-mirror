<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The owner enters what the printer can print; until then customers cannot design the T-shirt. */
class StudioSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function shirt(): Product
    {
        return Product::query()->create(['name' => 'Plain shirt', 'slug' => 'plain-shirt', 'type' => 'clothing', 'price_minor' => 2000, 'currency' => 'USD', 'published' => true]);
    }

    private function form(array $with = []): array
    {
        return $with + ['areas' => ['front' => ['w' => '300', 'h' => '400', 'safe' => '10'], 'back' => ['w' => '', 'h' => '', 'safe' => '']],
            'min_dpi' => '150', 'min_text' => '5', 'min_line' => '0.5', 'shirt' => '#ffffff', 'extra' => ['USD' => '4.99', 'EUR' => '', 'NGN' => '0']];
    }

    public function test_the_owner_opens_the_studio_of_a_shirt_and_closes_it_again(): void
    {
        $shirt = $this->shirt();
        $this->signIn($this->staff(Role::Owner));
        $this->get(route('admin.shop.studio', $shirt))->assertOk()->assertSee('Ask your printer');
        $this->put(route('admin.shop.studio', $shirt), $this->form())->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['front' => ['w' => 300, 'h' => 400, 'safe' => 10]], $shirt->refresh()->studio['areas']);
        $this->assertSame(['USD' => 499, 'NGN' => 0], $shirt->studio['extra'], 'an empty box is not a price');
        $this->assertTrue($shirt->hasStudio());
        $this->assertArrayHasKey('studio', ProductChange::query()->sole()->fields);
        $this->get(route('admin.shop.studio', $shirt))->assertSee('value="4.99"', false)->assertSee('value="0.5"', false);
        $this->put(route('admin.shop.studio', $shirt), $this->form(['areas' => [], 'min_dpi' => '', 'min_text' => '', 'min_line' => '', 'extra' => []]))->assertSessionHasNoErrors();
        $this->assertNull($shirt->refresh()->studio);
    }

    public function test_half_an_answer_from_the_printer_is_not_enough(): void
    {
        $shirt = $this->shirt();
        $this->signIn($this->staff(Role::Owner));
        $put = fn (array $with) => $this->put(route('admin.shop.studio', $shirt), $this->form($with));
        $put(['areas' => ['front' => ['w' => '300', 'h' => '', 'safe' => '10']]])->assertSessionHasErrors('areas.front.h');
        $put(['areas' => ['front' => ['w' => '300', 'h' => '400', 'safe' => '150']]])->assertSessionHasErrors('areas.front.safe');
        $put(['areas' => ['hat' => ['w' => '300', 'h' => '400', 'safe' => '1']]])->assertSessionHasErrors('areas');
        $put(['areas' => ['front' => ['w' => '900', 'h' => '900', 'safe' => '10']]])->assertSessionHasErrors('areas.front.h');
        $put(['min_dpi' => ''])->assertSessionHasErrors('min_dpi');
        $put(['shirt' => 'red'])->assertSessionHasErrors('shirt');
        $put(['extra' => ['USD' => '-1']])->assertSessionHasErrors('extra.USD');
        $this->assertNull($shirt->refresh()->studio);
    }

    public function test_only_people_who_run_the_shop_may(): void
    {
        $shirt = $this->shirt();
        $this->get(route('admin.shop.studio', $shirt))->assertRedirect();
        $this->signIn($this->staff(Role::Author));
        $this->put(route('admin.shop.studio', $shirt), $this->form())->assertForbidden();
        $this->signIn($this->staff(Role::Owner));
        $song = Product::query()->create(['name' => 'Song', 'slug' => 'song', 'type' => 'music', 'published' => true]);
        $this->get(route('admin.shop.studio', $song))->assertNotFound();
    }
}
