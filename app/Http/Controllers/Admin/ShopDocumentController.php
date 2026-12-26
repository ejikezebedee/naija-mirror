<?php

namespace App\Http\Controllers\Admin;

use App\Mail\ShopPaper;
use App\Models\Setting;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Services\AuditLogger;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Finance\PaperPdf;
use App\Services\Shop\Finance\Seller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/** Receipts and invoices in the office: find, open, send again, and the seller's details they need. */
class ShopDocumentController
{
    public function __construct(private readonly Documents $documents, private readonly Seller $seller, private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->allow('shop.papers');
        $data = $request->validate(['find' => ['nullable', 'string', 'max:40'], 'kind' => ['nullable', Rule::in(array_keys(ShopDocument::KINDS))]]);
        $find = trim((string) ($data['find'] ?? ''));

        return view('admin.shop.papers', ['find' => $find, 'kind' => $data['kind'] ?? '', 'missing' => $this->seller->missing(),
            'papers' => ShopDocument::query()->with('order:id,uuid')->when(isset($data['kind']), fn ($q) => $q->where('kind', $data['kind']))
                ->when($find !== '', fn ($q) => $q->where(fn ($q) => $q->where('number', strtoupper($find))->orWhereIn('order_id', ShopOrder::query()->found($find, false)->select('id'))))->orderByDesc('id')->paginate(50)->withQueryString()]);
    }

    public function show(ShopDocument $document): Response
    {
        $this->allow('shop.papers');

        return self::page($document, route('admin.shop.order', $document->order_id), route('admin.shop.papers.pdf', $document));
    }

    public function pdf(ShopDocument $document): Response|RedirectResponse
    {
        $this->allow('shop.papers');

        return self::file($document, route('admin.shop.papers.show', $document));
    }

    /** The link to the order, to the address the buyer ordered with. */
    public function send(ShopDocument $document): RedirectResponse
    {
        $this->allow('shop.papers');
        self::open($document);
        try {
            Mail::to($document->order->email)->send(new ShopPaper($document));
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['email' => 'The email did not leave. Email may not be working.']);
        }
        $this->audit->record('shop.paper_sent', $document->order, ['paper' => $document->number ?? $document->label()]);

        return back()->with('message', 'We emailed the buyer the link to this paper.');
    }

    public function invoice(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow('shop.papers');
        Gate::authorize('shop.books-write');
        try {
            $made = $this->documents->invoice($order, $request->user());
        } catch (\DomainException $no) {
            return back()->withErrors(['invoice' => $no->getMessage()]);
        }
        if ($made) {
            $this->audit->record('shop.invoice_made', $order);
        }

        return back()->with('message', $made ? 'The invoice is made.' : 'This order has an invoice already.');
    }

    public function seller(): View
    {
        $this->allow('shop.settings');

        return view('admin.shop.seller', ['details' => $this->seller->details(), 'missing' => $this->seller->missing(), 'since' => $this->seller->since(), 'years' => Setting::get('shop.documents.years')]);
    }

    public function saveSeller(Request $request): RedirectResponse
    {
        $this->allow('shop.settings');
        $line = ['nullable', 'string', 'max:160', 'not_regex:/[\x00-\x1F\x7F]/'];
        $long = ['nullable', 'string', 'max:600', 'not_regex:/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/'];
        $data = $request->validate(['name' => $line, 'street' => $line, 'city' => $line, 'country' => $line, 'tax_number' => $line, 'register' => $line, 'email' => ['nullable', 'email', 'max:160'], 'no_tax_note' => $long, 'footer' => $long, 'confirmed' => ['nullable', 'boolean']]);
        $this->seller->save($data, $request->user());
        $this->audit->record('shop.seller_changed', null, ['complete' => $this->seller->missing() === []]);

        return redirect()->route('admin.shop.seller')->with('message', $this->seller->missing() === [] ? 'Saved. Sales from now on get an invoice when the buyer gave a name and an address.' : 'Saved. No invoice is made yet: see what is missing.');
    }

    public function keep(Request $request): RedirectResponse
    {
        $this->allow('shop.settings');
        $years = $request->validate(['years' => ['nullable', 'integer', 'min:1', 'max:30']], ['years.*' => 'Write a number of years from 1 to 30, or leave it empty.'])['years'] ?? null;
        Setting::put('shop.documents.years', $years === null ? null : (int) $years, $request->user()->id);
        $this->audit->record('shop.papers_time', null, ['years' => $years]);

        return redirect()->route('admin.shop.seller')->with('message', 'Saved.');
    }

    public static function page(ShopDocument $paper, string $back, string $pdf): Response
    {
        self::open($paper);

        return response()->view('shop.paper', ['paper' => $paper, 'c' => $paper->content, 'back' => $back, 'pdf' => PaperPdf::can($paper) ? $pdf : null])->header('Cache-Control', 'private, no-store');
    }

    public static function file(ShopDocument $paper, string $page): Response|RedirectResponse
    {
        self::open($paper);
        if (! PaperPdf::can($paper)) {
            return redirect($page);
        }

        return response((new PaperPdf)->draw($paper), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$paper->fileName().'"', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff']);
    }

    private static function open(ShopDocument $paper): void
    {
        abort_if($paper->isGone(), 410, 'The time for this paper is over, so what was on it was deleted.');
        abort_unless($paper->isIntact(), 409, 'This paper is not as it was made. Contact us.');
    }

    private function allow(string $right): void
    {
        Gate::authorize($right);
        abort_unless(Documents::ready(), 404);
    }
}
