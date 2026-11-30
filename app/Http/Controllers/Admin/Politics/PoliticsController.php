<?php

namespace App\Http\Controllers\Admin\Politics;

use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/** Shared helpers for the newsroom politics controllers. Authorisation is checked in every action, never only in views. */
abstract class PoliticsController
{
    /** Anyone who may edit or verify may look at records. */
    protected function authorizeView(): void
    {
        abort_unless(Gate::any(['politics.manage', 'politics.verify']), 403);
    }

    protected function audit(string $event, Model $subject, array $context = []): void
    {
        app(AuditLogger::class)->record($event, $subject, $context);
    }

    protected function toEdit(string $type, Model $record, string $message): RedirectResponse
    {
        return redirect()->route('admin.politics.entity.edit', [$type, $record->getKey()])->with('message', $message);
    }
}
