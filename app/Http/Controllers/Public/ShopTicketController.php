<?php

namespace App\Http\Controllers\Public;

use App\Models\ShopCareFile;
use App\Models\ShopOrder;
use App\Models\ShopTicket;
use App\Models\ShopTicketMessage;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Care\Tickets;
use App\Services\Shop\Returns\Returns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** A buyer writes to the shop: from the page of an order, from the contact form, or through the link in our email. */
final class ShopTicketController
{
    private const WORDS = ['subject.*' => 'Write in a few words what it is about.', 'message.*' => 'Write your message, in 5,000 letters at most.', 'form.*' => 'Open the page again and try once more.'];

    public function __construct(private readonly Tickets $tickets) {}

    public function create(Request $request, ShopOrder $order): View
    {
        abort_unless(Tickets::isOpen() && $order->status !== ShopOrder::PENDING, 404);

        return view('shop.question', ['order' => $order, 'return' => $this->about($order, $request->query('return')), 'form' => (string) Str::uuid()]);
    }

    public function store(Request $request, ShopOrder $order): RedirectResponse
    {
        abort_unless(Tickets::isOpen() && $order->status !== ShopOrder::PENDING, 404);
        $data = $request->validate(['subject' => ['required', 'string', 'min:3', 'max:160'], 'message' => ['required', 'string', 'min:3', 'max:5000'], 'form' => ['required', 'uuid'], 'return' => ['nullable', 'string', 'max:12']] + CareFiles::rules(), self::WORDS + CareFiles::words());
        $return = $this->about($order, $data['return'] ?? null);
        $ticket = $this->tickets->open(['email' => $order->email, 'name' => $order->delivery['name'] ?? null, 'subject' => self::line($data['subject']), 'source' => $return === null ? 'order' : 'return', 'order_id' => $order->id, 'return_id' => $return?->id],
            $data['message'], array_values($request->file('photos', [])), $data['form']);

        return redirect()->route('shop.ticket', $ticket->uuid)->with('message', 'We got your message. We answer you by email, and here.');
    }

    /** From the contact form. Its own checks ran already; whoever writes there does not have to be the owner of the address, so no link is shown. */
    public function fromContact(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('contact', ['name' => ['nullable', 'string', 'max:100'], 'email' => ['required', 'email:rfc', 'max:255'], 'subject' => ['required', 'string', 'min:3', 'max:160'], 'message' => ['required', 'string', 'min:10', 'max:5000'], 'order' => ['nullable', 'string', 'max:20']],
            ['email.required' => 'Please give an email address so that we can answer you.']);
        $email = strtolower(trim($data['email']));
        $ticket = $this->tickets->open(['email' => $email, 'name' => $data['name'] ?? null, 'subject' => self::line($data['subject']), 'source' => 'form', 'order_id' => Tickets::orderOf($data['order'] ?? '', $email)?->id], $data['message'], [], (string) Str::uuid());

        return redirect()->route('contact')->with('enquiry_sent', $ticket->number);
    }

    public function show(string $ticket): View
    {
        return view('shop.ticket', ['ticket' => $this->find($ticket)->load(['talk.photos', 'order', 'return']), 'form' => (string) Str::uuid()]);
    }

    public function write(Request $request, string $ticket): RedirectResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'min:2', 'max:5000'], 'form' => ['required', 'uuid']] + CareFiles::rules(), self::WORDS + CareFiles::words());
        $this->tickets->write($this->find($ticket), ShopTicketMessage::CUSTOMER, $data['message'], array_values($request->file('photos', [])), $data['form']);

        return back()->with('message', 'We got it. We answer you by email, and here.');
    }

    public function solved(Request $request, string $ticket): RedirectResponse
    {
        $yes = $request->validate(['solved' => ['required', 'in:yes,no']], ['solved.*' => 'Choose yes or no.'])['solved'] === 'yes';
        abort_unless($this->tickets->solved($this->find($ticket), $yes), 409, 'You answered this already.');

        return back()->with('message', $yes ? 'Thank you.' : 'We look at it again. Write below what is still missing.');
    }

    public function photo(string $ticket, string $photo, CareFiles $files): BinaryFileResponse
    {
        return $files->show(ShopCareFile::query()->where('uuid', $photo)->whereIn('message_id', $this->find($ticket)->talk()->select('id'))->first());
    }

    private function find(string $uuid): ShopTicket
    {
        abort_unless(Tickets::ready(), 404);

        return ShopTicket::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function about(ShopOrder $order, mixed $number): ?\App\Models\ShopReturn
    {
        return is_string($number) && Returns::ready() ? $order->returns()->where('number', $number)->first() : null;
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
