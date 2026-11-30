<?php

namespace App\Http\Controllers\Admin;

use App\Models\Enquiry;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Newsroom inbox for messages sent through the public contact form. */
class EnquiryController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        Gate::authorize('enquiries.manage');
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['open', ...array_keys(Enquiry::STATUSES)])],
            'category' => ['nullable', Rule::in(array_keys(Enquiry::CATEGORIES))],
        ]);
        $status = $filters['status'] ?? 'open';

        $query = Enquiry::query()->with('handler:id,name')->latest();
        $status === 'open' ? $query->open() : $query->where('status', $status);
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        return view('admin.enquiries.index', [
            'enquiries' => $query->paginate(30)->withQueryString(),
            'status' => $status,
            'category' => $filters['category'] ?? null,
            'openCounts' => Enquiry::query()->open()->selectRaw('category, count(*) as total')->groupBy('category')->pluck('total', 'category'),
        ]);
    }

    public function show(Enquiry $enquiry): View
    {
        Gate::authorize('enquiries.manage');

        return view('admin.enquiries.show', ['enquiry' => $enquiry->load('handler:id,name')]);
    }

    public function update(Request $request, Enquiry $enquiry): RedirectResponse
    {
        Gate::authorize('enquiries.manage');
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Enquiry::STATUSES))],
            'internal_note' => ['nullable', 'string', 'max:5000'],
        ]);

        $previous = $enquiry->status;
        $closing = in_array($data['status'], ['closed', 'spam'], true);
        $enquiry->update([
            'status' => $data['status'],
            'internal_note' => $data['internal_note'] ?? null,
            'handled_by' => $request->user()->id,
            'closed_at' => $closing ? ($enquiry->closed_at ?? now()) : null,
        ]);
        $this->audit->record('enquiry.updated', 'Enquiry '.$enquiry->reference, ['from' => $previous, 'to' => $data['status']]);

        return redirect()->route('admin.enquiries.show', $enquiry)->with('message', 'Enquiry saved.');
    }
}
