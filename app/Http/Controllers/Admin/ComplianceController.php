<?php

namespace App\Http\Controllers\Admin;

use App\Mail\ComplaintUpdate;
use App\Models\Article;
use App\Models\Complaint;
use App\Models\CommunityReport;
use App\Models\Correction;
use App\Models\LegalMatter;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * Moderation centre and legal compliance (Master plan modules 20 and 27): reader complaints with decisions and
 * independent appeals, the restricted legal register, and the data-retention schedule.
 */
class ComplianceController
{
    public function __construct(private readonly AuditLogger $audit) {}

    // ---------------------------------------------------------------- complaints

    public function complaints(Request $request): View
    {
        Gate::authorize('complaints.manage');
        $show = $request->validate(['show' => ['nullable', 'in:open,appeals,closed']])['show'] ?? 'open';

        return view('admin.compliance.complaints', [
            'complaints' => Complaint::query()->with(['article', 'decider'])
                ->when($show === 'open', fn ($q) => $q->whereIn('status', ['received', 'investigating']))
                ->when($show === 'appeals', fn ($q) => $q->where('appeal_status', 'pending'))
                ->when($show === 'closed', fn ($q) => $q->whereNotNull('closed_at'))
                ->latest()->paginate(30)->withQueryString(),
            'show' => $show,
            'counts' => [
                'open' => Complaint::query()->whereIn('status', ['received', 'investigating'])->count(),
                'appeals' => Complaint::query()->where('appeal_status', 'pending')->count(),
            ],
        ]);
    }

    public function complaint(Complaint $complaint): View
    {
        Gate::authorize('complaints.manage');
        $this->audit->record('complaint.viewed', $complaint);

        return view('admin.compliance.complaint', [
            'complaint' => $complaint->load(['article', 'correction', 'decider', 'appealDecider']),
            'corrections' => $complaint->article_id ? Correction::query()->where('article_id', $complaint->article_id)->latest()->get() : collect(),
            'articles' => Article::query()->latest('publish_at')->limit(60)->get(['id', 'title']),
        ]);
    }

    public function updateComplaint(Request $request, Complaint $complaint): RedirectResponse
    {
        Gate::authorize('complaints.manage');
        $data = $request->validate([
            'action' => ['required', 'in:note,investigate,decide,withdraw,appeal'],
            'internal_note' => ['nullable', 'string', 'max:5000'],
            'article_id' => ['nullable', 'integer', 'exists:articles,id'],
            'status' => ['nullable', Rule::in(Complaint::DECISIONS)],
            'decision' => ['nullable', 'string', 'max:8000'],
            'correction_id' => ['nullable', 'integer', 'exists:corrections,id'],
            'appeal_status' => ['nullable', Rule::in(['allowed', 'dismissed'])],
            'appeal_decision' => ['nullable', 'string', 'max:8000'],
        ]);
        $user = $request->user();
        if (array_key_exists('internal_note', $data)) {
            $complaint->internal_note = $data['internal_note'];
        }
        if (! empty($data['article_id'])) {
            $complaint->article_id = (int) $data['article_id'];
        }

        $mail = null;
        switch ($data['action']) {
            case 'investigate':
                abort_unless($complaint->status === 'received', 409);
                $complaint->status = 'investigating';
                break;
            case 'withdraw':
                abort_unless(in_array($complaint->status, ['received', 'investigating'], true), 409);
                $complaint->status = 'withdrawn';
                $complaint->closed_at = now();
                break;
            case 'decide':
                abort_unless(in_array($complaint->status, ['received', 'investigating'], true), 409);
                if (empty($data['status']) || blank($data['decision'] ?? null)) {
                    throw ValidationException::withMessages(['decision' => 'Choose the outcome and explain the decision (the complainant receives this text).']);
                }
                if (! empty($data['correction_id']) && (int) Correction::query()->whereKey($data['correction_id'])->value('article_id') !== (int) $complaint->article_id) {
                    throw ValidationException::withMessages(['correction_id' => 'Link a correction on the same article.']);
                }
                $complaint->forceFill(['status' => $data['status'], 'decision' => $data['decision'], 'correction_id' => $data['correction_id'] ?? null,
                    'decided_by' => $user->id, 'decided_at' => now(), 'closed_at' => now()]);
                $mail = 'decided';
                break;
            case 'appeal':
                abort_unless($complaint->appeal_status === 'pending', 409);
                // Independence: the person who made the original decision may not decide the appeal.
                if ((int) $complaint->decided_by === (int) $user->id) {
                    throw ValidationException::withMessages(['appeal_status' => 'A different editor from the one who decided must review the appeal.']);
                }
                if (empty($data['appeal_status']) || blank($data['appeal_decision'] ?? null)) {
                    throw ValidationException::withMessages(['appeal_decision' => 'Choose the appeal outcome and explain it.']);
                }
                $complaint->forceFill(['appeal_status' => $data['appeal_status'], 'appeal_decision' => $data['appeal_decision'],
                    'appeal_decided_by' => $user->id, 'appeal_decided_at' => now(), 'closed_at' => now()]);
                $mail = 'appeal_decided';
                break;
        }
        $complaint->save();
        $this->audit->record('complaint.'.$data['action'], $complaint, ['status' => $complaint->status, 'appeal' => $complaint->appeal_status], $user);

        if ($mail !== null && filled($complaint->email)) {
            try {
                Mail::to($complaint->email)->queue(new ComplaintUpdate($complaint->fresh(['article', 'correction']), $mail));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return back()->with('message', 'Complaint '.$complaint->reference.' saved'.($mail ? ' and the complainant has been emailed' : '').'.');
    }

    // ---------------------------------------------------------------- legal register

    public function legal(): View
    {
        Gate::authorize('legal.register');
        $this->audit->record('legal.register_viewed', 'Legal register');

        return view('admin.compliance.legal', [
            'matters' => LegalMatter::query()->with(['article', 'owner'])->orderByRaw("status = 'closed'")->orderBy('deadline_on')->latest('received_on')->limit(200)->get(),
            'articles' => Article::query()->latest('publish_at')->limit(60)->get(['id', 'title']),
            'staff' => User::query()->where('is_active', true)->orderBy('name')->get()->filter(fn (User $u) => $u->canAccess('legal.register'))->values(),
        ]);
    }

    public function storeLegal(Request $request): RedirectResponse
    {
        Gate::authorize('legal.register');
        $matter = LegalMatter::create($this->validateLegal($request) + ['created_by' => $request->user()->id, 'status' => 'open']);
        $this->audit->record('legal.matter_created', $matter, ['type' => $matter->type], $request->user());

        return back()->with('message', 'Legal matter recorded.');
    }

    public function updateLegal(Request $request, LegalMatter $matter): RedirectResponse
    {
        Gate::authorize('legal.register');
        $data = $this->validateLegal($request) + $request->validate(['status' => ['required', Rule::in(array_keys(LegalMatter::STATUSES))]]);
        $matter->fill($data);
        $matter->closed_at = $data['status'] === 'closed' ? ($matter->closed_at ?? now()) : null;
        $matter->save();
        $this->audit->record('legal.matter_updated', $matter, ['status' => $matter->status], $request->user());

        return back()->with('message', 'Legal matter saved.');
    }

    private function validateLegal(Request $request): array
    {
        return $request->validate([
            'type' => ['required', Rule::in(array_keys(LegalMatter::TYPES))],
            'title' => ['required', 'string', 'max:250'],
            'counterparty' => ['nullable', 'string', 'max:200'],
            'article_id' => ['nullable', 'integer', 'exists:articles,id'],
            'received_on' => ['required', 'date'],
            'deadline_on' => ['nullable', 'date'],
            'summary' => ['nullable', 'string', 'max:8000'],
            'outcome' => ['nullable', 'string', 'max:8000'],
            'document_url' => ['nullable', 'url:https', 'max:2048'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
        ], ['document_url.url' => 'Link the document in your own document store (an https:// address).']);
    }

    // ---------------------------------------------------------------- retention schedule

    public function retention(): View
    {
        Gate::authorize('legal.register');

        return view('admin.compliance.retention', ['rules' => [
            ['Contact-form enquiries', 'Deleted '.(int) config('site.enquiry_retention_days').' days after they are closed; spam after '.(int) config('site.enquiry_spam_retention_days').' days', 'enquiries:prune (daily)'],
            ['Unconfirmed newsletter sign-ups', 'Deleted after '.(int) config('site.newsletter_pending_retention_days').' days', 'newsletter:prune-pending (daily)'],
            ['Membership orders nobody paid', 'Deleted after 30 days', 'membership:reconcile --all (daily)'],
            ['Friends’ names, addresses and messages in gifts', 'Deleted '.((int) config('membership.gift_valid_months') + 1).' months after payment', 'membership:reconcile --all (daily)'],
            ['Members and payment records', 'Kept while someone is a member, and as long as accounting and tax rules require', '—'],
            ['Newsletter subscribers', 'Kept until they unsubscribe (one click in every issue)', '—'],
            ['IP addresses in the audit log', 'Removed after '.(int) config('site.audit_ip_retention_days').' days (the hash chain stays verifiable)', 'audit:redact-ips (daily)'],
            ['Reader analytics', 'No IP addresses or browser details stored; daily visitor codes and the salt deleted after two days; daily totals kept', 'analytics:prune (every 10 minutes)'],
            ['Advert frequency counts', 'Deleted after two days', 'analytics:prune'],
            ['Community reports (accountability)', 'Contact details removed after '.CommunityReport::CONTACT_RETENTION_DAYS.' days; unconfirmed reports deleted after '.CommunityReport::CLOSED_RETENTION_DAYS.' days', 'accountability:prune-reports (daily)'],
            ['Complaints', 'Complainant name and email removed '.Complaint::RETENTION_DAYS.' days after closure; the complaint record stays', 'complaints:prune (daily)'],
            ['Reader comments', 'Display name and text, kept with the article. No email or IP address is stored: only scrambled codes of them (for first-comment checks, limits and bans); the network-address code is removed after '.(int) config('comments.ip_retention_days').' days, expired bans are deleted', 'comments:prune (daily)'],
            ['Stories readers sent (Storytellers)', 'Deleted '.(int) config('site.storytellers_refused_days').' days after we refuse them, '.(int) config('site.storytellers_waiting_days').' days after they arrive when nobody answers, '.(int) config('site.storytellers_unpublished_days').' days after they were taken off the site; the sender’s email address goes '.(int) config('site.storytellers_email_days').' days after the decision; a person without any story goes at once, or after '.(int) config('site.storytellers_empty_days').' days when the office made this person', 'storytellers:prune (daily)'],
            ['Backups', 'Nightly on the server, kept as described in the server runbook', 'server (cron)'],
        ]]);
    }
}
