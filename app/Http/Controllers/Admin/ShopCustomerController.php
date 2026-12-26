<?php

namespace App\Http\Controllers\Admin;

use App\Models\ShopCustomerNote;
use App\Services\AuditLogger;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Care\CustomerFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** The shop's buyers, for the people who answer them. The address of a page holds no email address, only its hash. */
final class ShopCustomerController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->allow();
        $group = $request->query('group');
        $group = is_string($group) && isset(CustomerFile::GROUPS[$group]) ? $group : 'all';
        $tag = is_string($request->query('tag')) && $request->query('tag') !== '' ? $request->query('tag') : null;

        return view('admin.shop.customers', ['customers' => CustomerFile::list($group, $tag), 'group' => $group, 'tag' => $tag, 'tags' => DB::table('shop_customer_tags')->distinct()->orderBy('tag')->pluck('tag')]);
    }

    /** By email address, sent in the form and never in the address of a page. */
    public function find(Request $request): RedirectResponse
    {
        $this->allow();
        $hash = app(CommentGuard::class)->emailHash($request->validate(['email' => ['required', 'email', 'max:255']], ['email.*' => 'Write the whole email address.'])['email']);

        return CustomerFile::of($hash) === null ? back()->withErrors(['email' => 'The shop does not know this email address.']) : redirect()->route('admin.shop.customers.show', $hash);
    }

    public function show(string $customer): View
    {
        $this->allow();

        return view('admin.shop.customer', CustomerFile::of($customer) ?? abort(404));
    }

    public function note(Request $request, string $customer): RedirectResponse
    {
        $this->known($customer);
        ShopCustomerNote::query()->create(['email_hash' => $customer, 'user_id' => $request->user()?->id, 'body' => $request->validate(['note' => ['required', 'string', 'max:2000']], ['note.*' => 'Write a note, in 2,000 letters at most.'])['note']]);

        return $this->done($customer, 'shop.customer_note');
    }

    public function forgetNote(string $customer, int $note): RedirectResponse
    {
        $this->allow();
        ShopCustomerNote::query()->where('email_hash', $customer)->findOrFail($note)->delete();

        return $this->done($customer, 'shop.customer_note_deleted');
    }

    public function tag(Request $request, string $customer): RedirectResponse
    {
        $this->known($customer);
        $tag = trim((string) preg_replace('/\s+/u', ' ', $request->validate(['tag' => ['required', 'string', 'max:40']], ['tag.*' => 'Write a short tag, 40 letters at most.'])['tag']));
        DB::table('shop_customer_tags')->insertOrIgnore(['email_hash' => $customer, 'tag' => $tag, 'created_at' => now()]);

        return $this->done($customer, 'shop.customer_tag');
    }

    public function untag(Request $request, string $customer): RedirectResponse
    {
        $this->allow();
        DB::table('shop_customer_tags')->where('email_hash', $customer)->where('tag', (string) $request->string('tag'))->delete();

        return $this->done($customer, 'shop.customer_tag_deleted');
    }

    private function done(string $customer, string $event): RedirectResponse
    {
        $this->audit->record($event, 'Buyer '.substr($customer, 0, 8));

        return redirect()->route('admin.shop.customers.show', $customer)->with('message', 'Saved.');
    }

    private function known(string $customer): void
    {
        $this->allow();
        abort_if(CustomerFile::of($customer) === null, 404);
    }

    private function allow(): void
    {
        abort_unless(CustomerFile::isOn(), 404);
        Gate::authorize('shop.care');
        Gate::authorize('shop.customers');
    }
}
