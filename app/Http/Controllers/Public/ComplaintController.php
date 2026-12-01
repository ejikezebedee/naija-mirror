<?php

namespace App\Http\Controllers\Public;

use App\Mail\ComplaintUpdate;
use App\Models\Article;
use App\Models\Complaint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/** Formal reader complaints about published content, and the complainant's appeal (signed link). */
class ComplaintController
{
    public function form(Request $request): View
    {
        return view('pages.complaint', ['articleUrl' => is_string($request->query('article')) ? mb_substr($request->query('article'), 0, 500) : null]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (filled($request->input('website'))) {
            return redirect()->route('complaints')->with('complaint', 'Thank you. We received your complaint.');
        }
        $data = $request->validateWithBag('complaint', [
            'type' => ['required', Rule::in(array_keys(Complaint::TYPES))],
            'article_url' => ['nullable', 'url:https,http', 'max:500'],
            'description' => ['required', 'string', 'min:20', 'max:8000'],
            'outcome_sought' => ['nullable', 'string', 'max:3000'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'understood' => ['accepted'],
        ], [
            'description.required' => 'Explain what is wrong and why.',
            'description.min' => 'Please explain the problem in a little more detail.',
            'name.required' => 'A formal complaint needs your name.',
            'email.required' => 'We need an email address to send you our decision.',
            'understood.accepted' => 'Please confirm you have read how we handle complaints.',
        ]);

        $complaint = Complaint::create([
            'reference' => self::reference(),
            'type' => $data['type'],
            'article_id' => self::articleFrom($data['article_url'] ?? null),
            'article_url' => $data['article_url'] ?? null,
            'description' => $data['description'],
            'outcome_sought' => $data['outcome_sought'] ?? null,
            'name' => $data['name'],
            'email' => $data['email'],
            'fingerprint' => hash_hmac('sha256', $request->ip().'|'.now()->toDateString(), (string) config('app.key')),
        ]);
        app(\App\Services\NewsroomNotifier::class)->toAbility('complaints.manage', 'complaint',
            'New complaint '.$complaint->reference.' ('.mb_strtolower(Complaint::TYPES[$complaint->type] ?? $complaint->type).')', route('admin.complaints.show', $complaint));

        // The acknowledgement contains nothing the visitor typed (only our reference), and any one address
        // receives at most three a day, so the form cannot be used to send messages to strangers.
        $key = 'complaint-ack:'.hash_hmac('sha256', mb_strtolower(trim($data['email'])), (string) config('app.key')).':'.now()->toDateString();
        Cache::add($key, 0, now()->addDay());
        if (Cache::increment($key) <= 3) {
            try {
                Mail::to($data['email'])->queue(new ComplaintUpdate($complaint, 'received'));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return redirect()->route('complaints')->with('complaint', 'Thank you. Your complaint '.$complaint->reference.' has reached our editors. We aim to reply within '.Complaint::RESPONSE_DAYS.' days.');
    }

    public function appealForm(string $complaint): View
    {
        $record = Complaint::query()->where('reference', $complaint)->firstOrFail();
        abort_unless($record->canBeAppealed() || $record->appealed_at !== null, 404);

        return view('pages.complaint-appeal', ['complaint' => $record, 'action' => request()->fullUrl()]);
    }

    public function appeal(Request $request, string $complaint): View
    {
        $record = Complaint::query()->where('reference', $complaint)->firstOrFail();
        abort_unless($record->canBeAppealed(), 410);
        $text = $request->validate(['appeal_text' => ['required', 'string', 'min:20', 'max:5000']], [
            'appeal_text.required' => 'Explain why the decision should be reviewed.',
            'appeal_text.min' => 'Please explain why in a little more detail.',
        ])['appeal_text'];

        // Only one appeal: claimed atomically.
        $claimed = Complaint::query()->whereKey($record->id)->whereNull('appealed_at')
            ->update(['appeal_text' => $text, 'appealed_at' => now(), 'appeal_status' => 'pending', 'closed_at' => null]);
        abort_unless($claimed === 1, 410);

        return view('newsletter.result', ['title' => 'Appeal received', 'message' => 'A different editor will review the decision on '.$record->reference.' and write to you.']);
    }

    private static function reference(): string
    {
        do {
            $reference = 'NC-'.Str::upper(Str::random(6));
        } while (DB::table('complaints')->where('reference', $reference)->exists());

        return $reference;
    }

    /** The story the complaint is about, when the address is one of ours. */
    private static function articleFrom(?string $url): ?int
    {
        if ($url === null || ! preg_match('#/(?:news|article)/([a-z0-9-]+)#', (string) parse_url($url, PHP_URL_PATH), $m)) {
            return null;
        }
        $id = Article::query()->where('slug', $m[1])->value('id')
            ?? DB::table('article_slug_history')->where('slug', $m[1])->value('article_id');

        return $id ? (int) $id : null;
    }
}
