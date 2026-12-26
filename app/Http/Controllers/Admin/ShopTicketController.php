<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Models\ShopCareFile;
use App\Models\ShopOrder;
use App\Models\ShopReadyAnswer;
use App\Models\ShopReturn;
use App\Models\ShopTicket;
use App\Models\ShopTicketMessage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Care\Tickets;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Messages of buyers in the office. Whoever opens these pages reads names and words, so both rights are needed. */
final class ShopTicketController
{
    public function __construct(private readonly Tickets $tickets, private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->allow();
        $show = in_array($request->query('show'), ['mine', 'waiting', 'solved', 'all'], true) ? $request->query('show') : 'open';
        $tickets = ShopTicket::query()->with(['order', 'user:id,name'])->when($show !== 'all', fn ($q) => match ($show) {
            'mine' => $q->where('user_id', $request->user()?->id)->where('status', '!=', ShopTicket::SOLVED), 'waiting' => $q->where('status', ShopTicket::WAITING), 'solved' => $q->where('status', ShopTicket::SOLVED), default => $q->whereIn('status', [ShopTicket::NEW, ShopTicket::OPEN]),
        })->when(in_array($show, ['open', 'mine'], true), fn ($q) => $q->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")->orderBy('last_message_at'))->orderByDesc('id')->paginate(50)->withQueryString();

        return view('admin.shop.tickets', ['tickets' => $tickets, 'show' => $show, 'figures' => $this->figures()]);
    }

    public function show(Request $request, ShopTicket $ticket): View
    {
        $this->allow();

        return view('admin.shop.ticket', ['ticket' => $ticket->load(['messages.photos', 'messages.user:id,name', 'order', 'return', 'user:id,name']), 'people' => $this->people(), 'form' => (string) Str::uuid(),
            'ready' => ShopReadyAnswer::query()->orderBy('title')->get(), 'chosen' => is_numeric($request->query('ready')) ? ShopReadyAnswer::query()->find((int) $request->query('ready')) : null]);
    }

    public function write(Request $request, ShopTicket $ticket): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['kind' => ['required', Rule::in([ShopTicketMessage::STAFF, ShopTicketMessage::NOTE])], 'message' => ['required', 'string', 'max:5000'], 'form' => ['required', 'uuid']] + CareFiles::rules(), ['message.*' => 'Write something, in 5,000 letters at most.'] + CareFiles::words());
        $left = $this->tickets->write($ticket, $data['kind'], $data['message'], array_values($request->file('photos', [])), $data['form'], $request->user());
        $note = $data['kind'] === ShopTicketMessage::NOTE;
        $this->audit->record($note ? 'shop.ticket_note' : 'shop.ticket_answered', $ticket, ['number' => $ticket->number], $request->user());

        return redirect()->route('admin.shop.tickets.show', $ticket)->with('message', $note ? 'The note is saved. The buyer never sees it.' : ($left ? 'Your answer was sent.' : 'Your answer is on the buyer’s page, but the email did not leave. Write to them once more later.'));
    }

    public function update(Request $request, ShopTicket $ticket): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(ShopTicket::STATUSES))], 'priority' => ['required', Rule::in(array_keys(ShopTicket::PRIORITIES))], 'user_id' => ['nullable', 'integer', Rule::in($this->people()->modelKeys())]], ['user_id.*' => 'Choose somebody who may answer buyers.', '*' => 'Choose from the list.']);
        $this->tickets->change($ticket, $data['status'], $data['priority'], isset($data['user_id']) ? (int) $data['user_id'] : null);
        $this->audit->record('shop.ticket_changed', $ticket, ['number' => $ticket->number, 'status' => $ticket->status, 'priority' => $ticket->priority, 'person' => $ticket->user_id], $request->user());

        return redirect()->route('admin.shop.tickets.show', $ticket)->with('message', 'Saved.');
    }

    /** We write first, about an order. */
    public function create(Request $request, ShopOrder $order): View
    {
        $this->allow();

        return view('admin.shop.ticket-new', ['order' => $order, 'return' => $this->about($order, $request->query('return')), 'form' => (string) Str::uuid()]);
    }

    public function store(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['subject' => ['required', 'string', 'min:3', 'max:160'], 'message' => ['required', 'string', 'max:5000'], 'form' => ['required', 'uuid'], 'return' => ['nullable', 'integer']] + CareFiles::rules(), ['subject.*' => 'Write in a few words what it is about.', 'message.*' => 'Write something, in 5,000 letters at most.'] + CareFiles::words());
        $ticket = $this->tickets->open(['email' => $order->email, 'name' => $order->delivery['name'] ?? null, 'subject' => $data['subject'], 'source' => 'staff', 'order_id' => $order->id, 'return_id' => $this->about($order, $data['return'] ?? null)?->id], $data['message'], array_values($request->file('photos', [])), $data['form'], $request->user());
        $this->audit->record('shop.ticket_made', $ticket, ['number' => $ticket->number, 'order' => $order->number()], $request->user());

        return redirect()->route('admin.shop.tickets.show', $ticket)->with('message', 'Your message was sent.');
    }

    public function photo(ShopTicket $ticket, string $photo, CareFiles $files): BinaryFileResponse
    {
        $this->allow();

        return $files->show(ShopCareFile::query()->where('uuid', $photo)->whereIn('message_id', $ticket->messages()->select('id'))->first());
    }

    /** The owner's hours, and the answers they wrote once. */
    public function care(): View
    {
        $this->own();

        return view('admin.shop.care', ['times' => Tickets::times(), 'ready' => ShopReadyAnswer::query()->orderBy('title')->get()]);
    }

    public function saveCare(Request $request): RedirectResponse
    {
        $this->own();
        $hours = ['nullable', 'integer', 'min:1', 'max:2000'];
        $data = $request->validate(['first_hours' => $hours, 'solve_hours' => $hours], ['*' => 'Write a whole number of hours, or leave it empty.']);
        $times = ['first_hours' => isset($data['first_hours']) ? (int) $data['first_hours'] : null, 'solve_hours' => isset($data['solve_hours']) ? (int) $data['solve_hours'] : null];
        Setting::put(Tickets::TIMES, $times, $request->user()?->id);
        $this->audit->record('shop.care_times', 'Times for messages', $times, $request->user());

        return back()->with('message', 'Saved.');
    }

    public function saveReady(Request $request, ?ShopReadyAnswer $answer = null): RedirectResponse
    {
        $this->own();
        $data = $request->validate(['title' => ['required', 'string', 'max:100'], 'body' => ['required', 'string', 'max:5000']], ['title.*' => 'Write a short name for it.', 'body.*' => 'Write the answer, in 5,000 letters at most.']);
        $answer ??= new ShopReadyAnswer;
        $answer->fill($data)->save();
        $this->audit->record('shop.ready_answer_saved', $answer, ['title' => $answer->title], $request->user());

        return back()->with('message', 'Saved.');
    }

    public function removeReady(Request $request, ShopReadyAnswer $answer): RedirectResponse
    {
        $this->own();
        $answer->delete();
        $this->audit->record('shop.ready_answer_deleted', $answer, ['title' => $answer->title], $request->user());

        return back()->with('message', 'Deleted.');
    }

    /**
     * How the last 90 days went.
     *
     * @return array{open: int, late: int, count: int, first: float|null, solve: float|null, yes: int, no: int}
     */
    private function figures(): array
    {
        $rows = ShopTicket::query()->where('source', '!=', 'staff')->where('created_at', '>=', now()->subDays(90))->toBase()->get(['created_at', 'first_answer_at', 'solved_at', 'was_solved']);
        $average = function (string $to) use ($rows): ?float {
            $done = $rows->whereNotNull($to);

            return $done->isEmpty() ? null : round($done->avg(fn (object $r) => strtotime((string) $r->{$to}) - strtotime((string) $r->created_at)) / 3600, 1);
        };

        return ['open' => ShopTicket::query()->whereIn('status', [ShopTicket::NEW, ShopTicket::OPEN])->count(), 'late' => ShopTicket::query()->whereIn('status', [ShopTicket::NEW, ShopTicket::OPEN])->whereNotNull('escalated_at')->count(), 'count' => $rows->count(),
            'first' => $average('first_answer_at'), 'solve' => $average('solved_at'), 'yes' => $rows->filter(fn (object $r) => $r->was_solved !== null && (bool) $r->was_solved)->count(), 'no' => $rows->filter(fn (object $r) => $r->was_solved !== null && ! $r->was_solved)->count()];
    }

    /** @return Collection<int, User> */
    private function people(): Collection
    {
        return User::query()->where('is_active', true)->where('is_system', false)->where('role', '!=', 'reader')->orderBy('name')->get()->filter(fn (User $u) => $u->canAccess('shop.care') && $u->canAccess('shop.customers'))->values();
    }

    private function about(ShopOrder $order, mixed $return): ?ShopReturn
    {
        return is_numeric($return) ? $order->returns()->find((int) $return) : null;
    }

    private function allow(): void
    {
        abort_unless(Tickets::ready(), 404);
        Gate::authorize('shop.care');
        Gate::authorize('shop.customers');
    }

    private function own(): void
    {
        abort_unless(Tickets::ready(), 404);
        Gate::authorize('shop.settings');
    }
}
