<?php

namespace App\Http\Controllers\Advertiser;

use App\Models\AdInvoice;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The advertiser's own invoices once issued (drafts are internal). Records and a printable page only: the site
 * takes no payments (no payment provider is active); an invoice is marked paid by staff with the bank reference.
 */
class InvoiceController
{
    use PortalScope;

    public function index(Request $request): View
    {
        $advertiser = $this->advertiser($request);

        return view('advertiser.invoices', [
            'advertiser' => $advertiser,
            'invoices' => AdInvoice::query()->where('advertiser_id', $advertiser->id)->where('status', '!=', 'draft')
                ->with('campaign')->latest('issued_on')->latest('id')->paginate(40),
        ]);
    }

    public function show(Request $request, int $invoice): View
    {
        $advertiser = $this->advertiser($request);
        $invoice = AdInvoice::query()->whereKey($invoice)->where('advertiser_id', $advertiser->id)->where('status', '!=', 'draft')
            ->with(['advertiser', 'campaign'])->firstOrFail();

        return view('advertiser.invoice', ['invoice' => $invoice]);
    }
}
