<?php

namespace App\Http\Controllers\Public;

use App\Mail\NewEnquiryAlert;
use App\Models\Enquiry;
use App\Models\Setting;
use App\Services\Shop\Care\Tickets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Public contact form. The message is stored in the newsroom inbox before the reader is told it
 * arrived. The optional newsroom alert carries only the category and reference, never the reader's
 * details or message, and the message text is never written to the application log.
 */
class EnquiryController
{
    public function store(Request $request): RedirectResponse
    {
        // Honeypot: a field people never see. Bots that fill it get the normal answer and nothing is stored.
        if (filled($request->input('website'))) {
            return redirect()->route('contact')->with('enquiry_sent', 'NM-RECEIVED');
        }

        // About an order: the shop's own people answer it (App\Services\Shop\Care\Tickets). Everything else is as it was.
        if ($request->input('category') === 'order' && Tickets::isOpen()) {
            return app(ShopTicketController::class)->fromContact($request);
        }

        $data = $request->validateWithBag('contact', [
            'category' => ['required', Rule::in(array_keys(Enquiry::CATEGORIES))],
            'name' => ['nullable', 'string', 'max:100'],
            'email' => [Rule::requiredIf(in_array($request->input('category'), Enquiry::EMAIL_REQUIRED, true)), 'nullable', 'email:rfc', 'max:255'],
            'subject' => ['required', 'string', 'min:3', 'max:160'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'article_url' => ['nullable', 'url:https,http', 'max:500'],
        ], [
            'email.required' => 'Please give an email address so that we can reply to this kind of request.',
        ]);

        $clean = fn (?string $value) => $value === null ? null : trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');

        $enquiry = Enquiry::query()->create([
            'reference' => Enquiry::newReference(),
            'category' => $data['category'],
            'name' => $clean($data['name'] ?? null) ?: null,
            'email' => isset($data['email']) ? strtolower(trim($data['email'])) : null,
            // Subjects are single-line.
            'subject' => str_replace(["\r", "\n"], ' ', (string) $clean($data['subject'])),
            'message' => (string) $clean($data['message']),
            'article_url' => $clean($data['article_url'] ?? null) ?: null,
            'status' => 'new',
            'fingerprint' => hash_hmac('sha256', $request->ip().'|'.now()->toDateString(), (string) config('app.key')),
        ]);

        // Optional alert to the newsroom (queued; a mail problem never affects the reader's submission).
        if ($to = Setting::get('notifications.enquiries_email')) {
            try {
                Mail::to($to)->queue(new NewEnquiryAlert($enquiry));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return redirect()->route('contact')->with('enquiry_sent', $enquiry->reference);
    }
}
