<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        Gate::authorize('audit.view');
        $data = $request->validate(['event' => ['nullable', 'string', 'max:70'], 'user' => ['nullable', 'integer']]);

        return view('admin.audit', [
            'logs' => AuditLog::query()->with('user')
                ->when($data['event'] ?? null, fn ($q, $e) => $q->where('event', 'like', str_replace(['%', '_'], ['\\%', '\\_'], $e).'%'))
                ->when($data['user'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
                ->latest('id')->paginate(50)->withQueryString(),
            'brokenAt' => AuditLog::query()->count() <= 20000 ? $this->audit->verify() : 'deferred',
            'filters' => $data,
        ]);
    }

    /** JSON Lines export including hashes, so the chain can be verified independently offsite. */
    public function export(): StreamedResponse
    {
        Gate::authorize('audit.view');
        $this->audit->record('audit.exported', 'Audit log');

        return response()->streamDownload(function () {
            foreach (AuditLog::query()->orderBy('id')->cursor() as $log) {
                echo json_encode([
                    'id' => $log->id,
                    'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
                    'user_id' => $log->user_id,
                    'event' => $log->event,
                    'subject' => $log->subject,
                    'ip' => $log->ip,
                    'context' => $log->context,
                    'prev_hash' => $log->prev_hash,
                    'hash' => $log->hash,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            }
        }, 'naija-mirror-audit-'.now()->format('Ymd-His').'.jsonl', ['Content-Type' => 'application/x-ndjson', 'Cache-Control' => 'private, no-store']);
    }
}
