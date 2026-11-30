<?php

namespace App\Http\Controllers\Admin;

use App\Models\Redirect;
use App\Services\AuditLogger;
use App\Services\Seo\RedirectValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class RedirectController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        Gate::authorize('seo.manage');

        return view('admin.redirects', ['redirects' => Redirect::query()->latest()->paginate(50)]);
    }

    public function store(Request $request, RedirectValidator $validator): RedirectResponse
    {
        Gate::authorize('seo.manage');
        $data = $request->validate([
            'source_path' => ['required', 'string', 'max:500'],
            'target' => ['nullable', 'required_unless:status_code,410', 'string', 'max:2048'],
            'status_code' => ['required', 'in:301,302,410'],
        ]);

        $clean = $validator->validate($data['source_path'], $data['target'] ?? null, (int) $data['status_code'], $request->user()->role === \App\Enums\Role::Owner);
        $redirect = Redirect::query()->updateOrCreate(
            ['source_path' => $clean['source_path']],
            ['target' => $clean['target'], 'status_code' => (int) $data['status_code'], 'created_by' => $request->user()->id],
        );
        $this->audit->record('seo.redirect_saved', $redirect, ['from' => $redirect->source_path, 'to' => $redirect->target, 'code' => $redirect->status_code]);

        return back()->with('message', 'Redirect saved.');
    }

    public function destroy(Redirect $redirect): RedirectResponse
    {
        Gate::authorize('seo.manage');
        $this->audit->record('seo.redirect_removed', $redirect, ['from' => $redirect->source_path, 'to' => $redirect->target]);
        $redirect->delete();

        return back()->with('message', 'Redirect removed.');
    }
}
