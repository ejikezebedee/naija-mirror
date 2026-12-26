<?php

namespace App\Http\Controllers\Public;

use App\Models\ProductQuestion;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopReturn;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Returns\ReturnRules;
use App\Services\Shop\Returns\Returns;
use App\Support\Rooms;
use App\Support\ShopSwitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** A buyer gives something back. The secret address of the order opens it, with or without an account, like the order itself. */
final class ShopReturnController
{
    public function __construct(private readonly Returns $returns) {}

    public function create(ShopOrder $order): View
    {
        abort_unless(Returns::isOpen() && $order->isPaid(), 404);

        return view('shop.return', ['order' => $order, 'rules' => ReturnRules::all(), 'form' => (string) Str::uuid(), 'lines' => $this->lines($order)]);
    }

    public function store(Request $request, ShopOrder $order): RedirectResponse
    {
        abort_unless(Returns::isOpen() && $order->isPaid(), 404);
        $data = $request->validate(self::pieces() + ['reason' => ['required', Rule::in(array_keys(ShopReturn::REASONS))], 'wish' => ['required', Rule::in(array_keys(ShopReturn::WISHES))], 'words' => ['nullable', 'string', 'max:2000'],
            'sizes' => ['nullable', 'array'], 'sizes.*' => ['nullable', 'string', 'max:100']] + CareFiles::rules(), ['reason.*' => 'Choose why.', 'wish.*' => 'Choose what you would like.', 'words.*' => 'Write 2,000 letters at most.', 'pieces.*' => 'Choose what it is about.', 'form.*' => 'Open the page again and try once more.'] + CareFiles::words());
        $pieces = self::chosen($data['pieces']);
        $sizes = [];
        if ($data['wish'] === 'size') {
            foreach ($order->items()->with('product')->whereKey(array_keys($pieces))->get() as $line) {
                $size = $data['sizes'][$line->id] ?? null;
                if ($line->product === null || ! $line->product->options || $size === null || ! $line->product->hasOption($size)) {
                    throw ValidationException::withMessages(['sizes.'.$line->id => $line->product?->options ? 'Choose the size you want.' : 'This has no other sizes. Choose something else you would like.']);
                }
                $sizes[$line->id] = $size;
            }
        }
        $return = $this->returns->ask($order, $pieces, $sizes, ['reason' => $data['reason'], 'wish' => $data['wish'], 'words' => $data['words'] ?? null], array_values($request->file('photos', [])), $data['form']);

        return redirect()->route('shop.return.show', [$order->uuid, $return->uuid]);
    }

    public function show(ShopOrder $order, string $return): View
    {
        return view('shop.return-show', ['order' => $order, 'return' => $this->find($order, $return), 'rules' => ReturnRules::all()]);
    }

    public function cancel(ShopOrder $order, string $return): RedirectResponse
    {
        abort_unless($this->returns->cancel($this->find($order, $return)), 409, 'This cannot be taken back any more.');

        return back()->with('message', 'You took your request back.');
    }

    public function object(Request $request, ShopOrder $order, string $return): RedirectResponse
    {
        $words = $request->validate(['words' => ['required', 'string', 'min:3', 'max:2000']], ['words.*' => 'Write why you see it differently, in 2,000 letters at most.'])['words'];
        abort_unless($this->returns->object($this->find($order, $return), $words), 409, 'This was asked already.');

        return back()->with('message', 'We look at it again and write to you.');
    }

    public function track(Request $request, ShopOrder $order, string $return): RedirectResponse
    {
        $data = $request->validate(['carrier_name' => ['nullable', 'string', 'max:80'], 'tracking' => ['nullable', 'string', 'max:200']], ['carrier_name.*' => 'Write a shorter name.', 'tracking.*' => 'Write a shorter number.']);
        abort_unless($this->returns->track($this->find($order, $return), $data['carrier_name'] ?? null, $data['tracking'] ?? null), 409, 'This cannot be changed any more.');

        return back()->with('message', 'Thank you. We tell you when it arrives.');
    }

    public function label(ShopOrder $order, string $return): View
    {
        $return = $this->find($order, $return);
        abort_unless($return->status === ShopReturn::APPROVED && $return->send_back && ReturnRules::all()['address'] !== null, 404);

        return view('shop.return-label', ['return' => $return, 'order' => $order, 'to' => ReturnRules::all()['address'], 'back' => route('shop.return.show', [$order->uuid, $return->uuid])]);
    }

    public function photo(ShopOrder $order, string $return, string $photo, CareFiles $files): BinaryFileResponse
    {
        return $files->show($this->find($order, $return)->photos()->where('uuid', $photo)->first());
    }

    /** The shop's own questions and answers in one place, with how to give something back. */
    public function help(Request $request): View
    {
        abort_unless(ShopSwitch::Help->isOn() && Rooms::shopEnabled(), 404);
        $q = trim(mb_substr((string) $request->string('q'), 0, 100));
        $all = ProductQuestion::everywhere();
        $found = $q === '' ? $all : $all->filter(fn (ProductQuestion $one) => mb_stripos($one->question.' '.$one->answer, $q) !== false);

        return view('shop.help', ['rules' => ReturnRules::all(), 'q' => $q, 'all' => $all->count(), 'questions' => $found->groupBy(fn (ProductQuestion $one) => (string) $one->product?->name)]);
    }

    /** The withdrawal of somebody who has the order's address: they choose the pieces. */
    public function withdrawal(ShopOrder $order): View
    {
        abort_unless(Returns::canWithdraw() && $order->isPaid(), 404);

        return view('shop.withdraw-order', ['order' => $order, 'form' => (string) Str::uuid(), 'lines' => $this->lines($order), 'before' => Returns::covered($order)]);
    }

    /** They asked for something else before, and withdraw from the order now. */
    public function withdrawInstead(ShopOrder $order, string $return): RedirectResponse
    {
        abort_unless(Returns::canWithdraw() && $order->isPaid(), 404);
        $found = $this->find($order, $return);
        if (! $this->returns->withdrawInstead($found) && $found->newOrder?->isPaid()) {
            return redirect()->route('shop.order.withdraw', $found->newOrder->uuid)->with('message', 'We made an order with your new pieces already. You can withdraw from it here.');
        }

        return redirect()->route('shop.return.show', [$order->uuid, $return]);
    }

    public function withdraw(Request $request, ShopOrder $order): RedirectResponse
    {
        abort_unless(Returns::canWithdraw() && $order->isPaid(), 404);
        $data = $request->validate(self::pieces(), ['pieces.*' => 'Choose what it is about.', 'form.*' => 'Open the page again and try once more.']);
        $return = $this->returns->ask($order, self::chosen($data['pieces']), [], ['reason' => 'withdraw', 'wish' => 'money'], [], $data['form'], ShopReturn::WITHDRAWAL);

        return redirect()->route('shop.return.show', [$order->uuid, $return->uuid]);
    }

    /** The withdrawal of somebody without that address: first they type, then they see it once more and confirm. */
    public function form(): View
    {
        abort_unless(Returns::canWithdraw(), 404);

        return view('shop.withdraw', ['step' => 'type']);
    }

    public function check(Request $request): View
    {
        abort_unless(Returns::canWithdraw(), 404);

        return view('shop.withdraw', ['step' => 'confirm', 'form' => (string) Str::uuid()] + $this->who($request));
    }

    public function confirm(Request $request): View
    {
        abort_unless(Returns::canWithdraw(), 404);
        $form = $request->validate(['form' => ['required', 'uuid']], ['form.*' => 'Open the page again and try once more.'])['form'];
        ['number' => $number, 'email' => $email] = $this->who($request);
        // After the answer has left, so it takes the same time whether there is such an order or not.
        app()->terminating(fn () => rescue(fn () => $this->returns->withdraw($number, $email, $form)));

        return view('shop.withdraw', ['step' => 'done']);
    }

    /** @return array{number: string, email: string} */
    private function who(Request $request): array
    {
        $request->merge(['number' => mb_strtoupper(trim((string) $request->string('number'), " \t\n\r#")), 'email' => trim((string) $request->string('email'))]);

        /** @var array{number: string, email: string} */
        return $request->validate(['number' => ['required', 'regex:/^[0-9A-F]{8}$/'], 'email' => ['required', 'email', 'max:255']], ['number.*' => 'Write the order number from your receipt: eight letters and numbers.', 'email.*' => 'Write the email address you ordered with.']);
    }

    private function find(ShopOrder $order, string $return): ShopReturn
    {
        abort_unless(Returns::ready(), 404);

        return $order->returns()->with(['items.line', 'photos'])->where('uuid', $return)->firstOrFail()->setRelation('order', $order);
    }

    /** @return \Illuminate\Support\Collection<int, array{line: ShopOrderItem, left: int, sort: string}> */
    private function lines(ShopOrder $order): \Illuminate\Support\Collection
    {
        $left = Returns::left($order);

        return $order->items()->with('product')->get()->filter(fn (ShopOrderItem $line) => isset($left[$line->id]))->map(fn (ShopOrderItem $line) => ['line' => $line, 'left' => $left[$line->id], 'sort' => ReturnRules::sort($line)])->values()->toBase();
    }

    /**
     * @param  array<array-key, mixed>  $typed
     * @return array<int, int> by order line
     */
    private static function chosen(array $typed): array
    {
        if (array_filter(array_keys($typed), is_string(...)) !== []) {
            throw ValidationException::withMessages(['pieces' => 'Open the page again and choose what it is about.']);
        }

        return array_filter(array_map(intval(...), $typed));
    }

    /** @return array<string, list<string>> */
    private static function pieces(): array
    {
        return ['form' => ['required', 'uuid'], 'pieces' => ['required', 'array', 'max:200'], 'pieces.*' => ['nullable', 'integer', 'min:0', 'max:10000']];
    }
}
