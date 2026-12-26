<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Models\ShopReturn;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Returns\ReturnRules;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Returns\Worth;
use App\Support\Money;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Returns in the office: one list, one page each, and the owner's rules. */
final class ShopReturnController
{
    /** What each step needs besides seeing orders: one of these rights. */
    private const NEEDS = ['approve' => ['shop.care'], 'refuse' => ['shop.care'], 'close' => ['shop.care'], 'received' => ['shop.care', 'shop.send'], 'inspect' => ['shop.stock'], 'money' => ['shop.refund'], 'replace' => ['shop.refund']];

    public function __construct(private readonly Returns $returns, private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->open();
        $show = in_array($request->query('show'), ['all', 'done'], true) ? $request->query('show') : 'open';

        return view('admin.shop.returns', ['show' => $show, 'open' => ShopReturn::query()->waiting()->count(),
            'returns' => ShopReturn::query()->with(['order', 'items.line', 'refund'])->when($show === 'open', fn ($q) => $q->waiting()->orderBy('id'))->when($show === 'done', fn ($q) => $q->whereNotIn('id', ShopReturn::query()->waiting()->select('id')))->orderByDesc('id')->paginate(50)->withQueryString()]);
    }

    public function show(ShopReturn $return): View
    {
        $this->open();
        $return->load(['order', 'items.line.product', 'photos', 'events.user', 'refund', 'newOrder']);

        return view('admin.shop.return', ['return' => $return, 'order' => $return->order, 'rules' => ReturnRules::all(), 'worth' => $return->canBeSettled() && Gate::allows('shop.money') ? Worth::of($return) : null,
            'from' => ShopReturn::query()->where('new_order_id', $return->order_id)->first(), 'refusals' => array_intersect_key(ShopReturn::REFUSALS, array_flip(Returns::refusals($return)))]);
    }

    public function step(Request $request, ShopReturn $return, string $step): RedirectResponse
    {
        $this->open();
        abort_unless(Gate::any(self::NEEDS[$step] ?? abort(404)), 403);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        try {
            $done = $this->{$step}($request, $return, $user);
        } catch (DomainException $no) {
            return back()->withInput()->withErrors(['refund' => $no->getMessage()]);
        }
        abort_unless($done, 409, 'Somebody did this already. Open the page again to see how it stands.');
        $this->audit->record('shop.return_'.$step, $return, ['number' => $return->number, 'status' => $return->status] + ($step === 'money' ? ['minor' => $return->refund_minor] : []), $user);

        return redirect()->route('admin.shop.returns.show', $return)->with('message', match ($step) {
            'approve' => 'Accepted. The buyer gets an email.', 'refuse' => 'Refused. The buyer gets an email with your reason.', 'received' => 'Written down. The buyer gets an email.', 'inspect' => 'Written down.',
            'money' => $return->refund?->state === \App\Models\ShopRefund::ASKED ? 'Written down. No money moved yet: open the order and give it back there.' : 'Written down. The buyer gets an email.', 'replace' => 'A free order was made. It is in the list of parcels to send.', default => 'Closed. The buyer gets an email.',
        });
    }

    public function label(ShopReturn $return): View
    {
        $this->open();
        Gate::authorize('shop.customers');
        abort_if(ReturnRules::all()['address'] === null, 404);

        return view('shop.return-label', ['return' => $return, 'order' => $return->order, 'to' => ReturnRules::all()['address'], 'back' => route('admin.shop.returns.show', $return)]);
    }

    public function photo(ShopReturn $return, string $photo, CareFiles $files): BinaryFileResponse
    {
        $this->open();
        Gate::authorize('shop.customers');

        return $files->show($return->photos()->where('uuid', $photo)->first());
    }

    public function rules(): View
    {
        abort_unless(Returns::ready(), 404);
        Gate::authorize('shop.settings');

        return view('admin.shop.return-rules', ['rules' => ReturnRules::all()]);
    }

    public function saveRules(Request $request): RedirectResponse
    {
        abort_unless(Returns::ready(), 404);
        Gate::authorize('shop.settings');
        $data = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:3650'], 'pays' => ['nullable', Rule::in(array_keys(ReturnRules::PAYS))], 'pays_fault' => ['nullable', Rule::in(array_keys(ReturnRules::PAYS))],
            'address' => ['nullable', 'string', 'max:500'], 'own' => ['nullable', 'string', 'max:500'], 'files' => ['nullable', 'string', 'max:500']],
            ['days.*' => 'Write a whole number of days, or leave it empty.', 'pays*' => 'Choose who pays, or leave it open.', '*.max' => 'Write 500 letters at most.']);
        Setting::put(ReturnRules::KEY, ['days' => isset($data['days']) ? (int) $data['days'] : null] + array_map(fn ($text) => is_string($text) && trim($text) !== '' ? trim(str_replace("\r\n", "\n", $text)) : null, array_replace(ReturnRules::EMPTY, $data)), $request->user()?->id);
        $this->audit->record('shop.return_rules', 'Rules for returns', ['days' => $data['days'] ?? null, 'pays' => $data['pays'] ?? null, 'pays_fault' => $data['pays_fault'] ?? null], $request->user());

        return back()->with('message', 'Saved.');
    }

    private function approve(Request $request, ShopReturn $return, User $user): bool
    {
        $data = $request->validate(['send_back' => ['required', 'boolean'], 'answer' => ['nullable', 'string', 'max:2000']], ['send_back.*' => 'Say whether the buyer has to send it back.', 'answer.*' => 'Write 2,000 letters at most.']);

        return $this->returns->approve($return, (bool) $data['send_back'], $data['answer'] ?? null, $user);
    }

    private function refuse(Request $request, ShopReturn $return, User $user): bool
    {
        $data = $request->validate(['refusal' => ['required', Rule::in(array_keys(ShopReturn::REFUSALS))], 'answer' => ['required', 'string', 'max:2000']], ['refusal.*' => 'Choose why.', 'answer.*' => 'Write for the buyer why, in 2,000 letters at most.']);

        return $this->returns->refuse($return, $data['refusal'], $data['answer'], $user);
    }

    private function close(Request $request, ShopReturn $return, User $user): bool
    {
        return $this->returns->close($return, $request->validate(['answer' => ['required', 'string', 'max:2000']], ['answer.*' => 'Write for the buyer how it was solved, in 2,000 letters at most.'])['answer'], $user);
    }

    private function received(Request $request, ShopReturn $return, User $user): bool
    {
        return $this->returns->received($return, $user);
    }

    private function inspect(Request $request, ShopReturn $return, User $user): bool
    {
        $number = ['nullable', 'integer', 'min:0', 'max:10000'];
        $data = $request->validate(['lines' => ['required', 'array'], 'lines.*.back' => $number, 'lines.*.bad' => $number, 'lines.*.missing' => $number, 'lines.*.condition' => ['required', Rule::in(array_keys(ShopReturn::CONDITIONS))]], ['lines.*.condition.*' => 'Say how it looks.', 'lines*' => 'Write whole numbers.']);

        return $this->returns->inspect($return, array_map(fn (array $line) => ['back' => (int) ($line['back'] ?? 0), 'bad' => (int) ($line['bad'] ?? 0), 'missing' => (int) ($line['missing'] ?? 0), 'condition' => (string) $line['condition']], $data['lines']), $user);
    }

    private function money(Request $request, ShopReturn $return, User $user): bool
    {
        $request->merge(['amount' => Money::typed($request->input('amount'), $return->order->currency)]);
        $data = $request->validate(ShopRefundController::amount() + ['extras' => ['nullable', 'in:back,keep'], 'answer' => ['nullable', 'string', 'max:2000']], ['amount.*' => 'Write the amount like 39.99, or leave it empty for the calculated one.', 'extras.*' => 'Say whether the delivery goes back too.', 'answer.*' => 'Write 2,000 letters at most.']);

        return $this->returns->giveBack($return, isset($data['amount']) ? Money::minor($data['amount']) : null, isset($data['extras']) ? $data['extras'] === 'back' : null, $data['answer'] ?? null, $user);
    }

    private function replace(Request $request, ShopReturn $return, User $user): bool
    {
        return $this->returns->replace($return, $request->validate(['sizes' => ['nullable', 'array'], 'sizes.*' => ['nullable', 'string', 'max:100']])['sizes'] ?? [], $user);
    }

    private function open(): void
    {
        abort_unless(Returns::ready(), 404);
        Gate::authorize('shop.orders');
    }
}
