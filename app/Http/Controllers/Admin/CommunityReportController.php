<?php

namespace App\Http\Controllers\Admin;

use App\Models\CommunityReport;
use App\Models\PublicProject;
use App\Services\AuditLogger;
use App\Support\Accountability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Moderation queue for readers' accountability reports. Nothing here is published automatically. */
class CommunityReportController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        Gate::authorize('community.reports');
        $status = $request->validate(['status' => ['nullable', Rule::in(array_keys(Accountability::REPORT_STATUSES))]])['status'] ?? null;

        return view('admin.community-reports.index', [
            'reports' => CommunityReport::query()->with(['project', 'handler'])
                ->when($status, fn ($q, $s) => $q->where('status', $s), fn ($q) => $q->whereIn('status', ['new', 'checking']))
                ->latest()->paginate(30)->withQueryString(),
            'status' => $status,
            'counts' => CommunityReport::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function show(CommunityReport $report): View
    {
        Gate::authorize('community.reports');
        $this->audit->record('community_report.viewed', $report);

        return view('admin.community-reports.show', [
            'report' => $report->load(['project', 'handler']),
            'projects' => PublicProject::query()->orderBy('title')->get(['id', 'title', 'state']),
        ]);
    }

    public function update(Request $request, CommunityReport $report): RedirectResponse
    {
        Gate::authorize('community.reports');
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Accountability::REPORT_STATUSES))],
            'staff_note' => ['nullable', 'string', 'max:5000'],
            'project_id' => ['nullable', 'integer', 'exists:public_projects,id'],
            'forget_contact' => ['nullable', 'boolean'],
        ]);
        $report->fill([
            'status' => $data['status'],
            'staff_note' => $data['staff_note'] ?? null,
            'project_id' => $data['project_id'] ?? null,
            'handled_by' => $request->user()->id,
        ]);
        if (! empty($data['forget_contact'])) {
            $report->contact = null;
        }
        $report->save();
        $this->audit->record('community_report.updated', $report, ['status' => $report->status, 'contact_removed' => ! empty($data['forget_contact'])], $request->user());

        return back()->with('message', 'Report '.$report->reference.' saved as "'.$report->statusLabel().'".');
    }
}
