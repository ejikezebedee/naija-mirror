<?php

namespace App\Http\Controllers\Public;

use App\Models\ShopPartner;
use App\Services\Analytics\BotDetector;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Customers;
use App\Services\Shop\Partners;
use App\Support\Cart;
use App\Support\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/** Links that bring buyers, and what the people behind them see. Nothing here tells them who bought. */
final class ShopPartnerController
{
    /** Someone came through a link. Only this visitor's own session remembers it. */
    public function visit(Request $request, string $code, BotDetector $bots): RedirectResponse
    {
        $partner = Shop::enabled() ? Partners::byCode($code) : null;
        // Their own link does nothing for them.
        if ($partner === null || $partner->email_hash === $request->session()->get('reader_hash')) {
            return redirect()->route('shop');
        }
        if (! $bots->isBot($request->userAgent())) {
            $partner->increment('visits');
        }
        $request->session()->put(ShopPartner::SESSION, $partner->code);
        $cart = new Cart($request->session());
        if (Partners::discount($partner->code)?->runs() && ($cart->choices()['code'] ?? null) === null) {
            $cart->choose(['code' => $partner->code] + $cart->choices());
        }

        return redirect()->route('shop')->with('partner', $partner->kind);
    }

    /** The customer's own link for friends. */
    public function invite(Request $request): RedirectResponse
    {
        abort_unless(Partners::open(ShopPartner::FRIEND) && Customers::ready(), 404);
        Partners::invite($this->reader($request));

        return redirect()->route('reader')->with('account', 'Your link is ready.');
    }

    public function page(Request $request): Response
    {
        abort_unless(Shop::enabled(), 404);
        $reader = $request->session()->get('reader_hash');
        $partner = is_string($reader) && Partners::ready() ? ShopPartner::query()->where('email_hash', $reader)->where('kind', ShopPartner::AFFILIATE)->first() : null;
        // A partner still sees what they earned when the owner closed the programme.
        abort_unless(Partners::open(ShopPartner::AFFILIATE) || $partner !== null, 404);

        return response()->view('shop.partners', ['rules' => Partners::affiliate(), 'open' => Partners::open(ShopPartner::AFFILIATE), 'partner' => $partner, 'signedIn' => is_string($reader),
            'commissions' => $partner?->commissions()->latest('id')->limit(200)->get() ?? collect(), 'payouts' => $partner?->payouts()->latest('id')->get() ?? collect()])->header('Cache-Control', 'private, no-store');
    }

    public function join(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled() && Partners::open(ShopPartner::AFFILIATE) && Customers::ready(), 404);
        $reader = $this->reader($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'], 'email' => ['required', 'string', 'max:255', 'email:rfc,filter'], 'about' => ['required', 'string', 'min:10', 'max:1000'], 'agree' => ['accepted']],
            ['agree.*' => 'Tick the box to go on.'], ['email' => 'email address', 'about' => 'answer']);
        // The code by email proved this address, so nobody can write down somebody else's.
        if (app(CommentGuard::class)->emailHash($data['email']) !== $reader) {
            throw ValidationException::withMessages(['email' => 'Write the email address you signed in with.']);
        }
        ShopPartner::query()->createOrFirst(['email_hash' => $reader, 'kind' => ShopPartner::AFFILIATE],
            ['code' => ShopPartner::freeCode(ShopPartner::AFFILIATE), 'name' => trim($data['name']), 'email' => trim($data['email']), 'about' => trim($data['about']), 'status' => ShopPartner::ASKED]);

        return redirect()->route('shop.partners')->with('partner', 'asked');
    }

    private function reader(Request $request): string
    {
        $reader = $request->session()->get('reader_hash');

        return is_string($reader) ? $reader : throw new \Illuminate\Http\Exceptions\HttpResponseException(redirect()->route('reader'));
    }
}
