<?php

namespace App\Http\Controllers\Public;

use App\Models\Product;
use App\Services\Shop\BackInStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** "Tell me when it is back": asking, the link that confirms it, and the link that stops it. No sign-in anywhere. */
final class BackInStockController
{
    public function __construct(private readonly BackInStock $back) {}

    public function ask(Request $request): RedirectResponse
    {
        abort_unless(BackInStock::isOpen(), 404);
        $data = $request->validate(['product' => ['required', 'integer'], 'size' => ['nullable', 'string', 'max:40'], 'email' => ['required', 'string', 'max:255', 'email:rfc,filter'], 'language' => ['nullable', 'string', 'max:5']],
            ['email.*' => 'Write your email address.'], ['email' => 'email address']);
        $product = Product::query()->onSale()->findOrFail($data['product']);
        $page = redirect()->to($product->url());
        if (filled($request->input('website'))) {
            return $page->with('care', $this->answer()); // honeypot: pretend success, store nothing
        }
        if (! in_array($size = (string) ($data['size'] ?? ''), BackInStock::soldOut($product), true)) {
            return $page->withErrors(['size' => $size === '' && $product->options ? 'Choose a size.' : 'It is not sold out now. Look at the page again.']);
        }
        $this->back->ask($data['email'], $product, $size, $data['language'] ?? null);

        return $page->with('care', $this->answer());
    }

    /** Opening the page alone confirms nothing: some mail programs open every link. */
    public function page(string $token): View
    {
        $wish = $this->back->find($token);

        return view('shop.back-in-stock', $wish === null ? $this->tooOld() : ['title' => 'Tell me when it is back', 'text' => 'One email when this can be bought again:', 'what' => $wish->what(), 'action' => route('shop.back.confirm', $token), 'button' => 'Yes, email me once']);
    }

    public function confirm(string $token): View
    {
        $wish = $this->back->find($token);
        if ($wish !== null && $wish->confirmed_at === null) {
            $wish->update(['confirmed_at' => now()]);
        }

        return view('shop.back-in-stock', $wish === null ? $this->tooOld() : ['title' => 'Thank you', 'text' => 'We email you once when it can be bought again. We keep no piece for you.', 'what' => $wish->what()]);
    }

    public function stopPage(Request $request): View
    {
        return view('shop.back-in-stock', ['title' => 'Stop these emails', 'text' => 'Do you want no emails about products that are back?', 'action' => $request->fullUrl(), 'button' => 'Stop these emails']);
    }

    /** Also what mail programs call for their own "unsubscribe" button (RFC 8058). Works also when this part is switched off. */
    public function stop(string $person): View
    {
        $this->back->stop($person);

        return view('shop.back-in-stock', ['title' => 'Stop these emails', 'text' => 'Done. We deleted your address and everything you asked for here.']);
    }

    private function answer(): string
    {
        return 'Thank you. If we can write to this address, we send you a link to confirm it. Look in your inbox.';
    }

    /** @return array{title: string, text: string} */
    private function tooOld(): array
    {
        return ['title' => 'This link does not work any more', 'text' => 'It is too old, or we wrote to you already. You can ask again on the page of the product.'];
    }
}
