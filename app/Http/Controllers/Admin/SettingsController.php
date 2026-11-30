<?php

namespace App\Http\Controllers\Admin;

use App\Models\Media;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Publisher identity, editorial contacts, policy texts and reader features.
 * These feed the About/Contact/Policy pages and the Organization structured data.
 */
class SettingsController
{
    public const FIELDS = [
        'publisher.legal_name' => ['required', 'string', 'max:200'],
        'publisher.address' => ['nullable', 'string', 'max:500'],
        'publisher.registration' => ['nullable', 'string', 'max:200'],
        'publisher.founding_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
        'publisher.logo_media_id' => ['nullable', 'integer'],
        'publisher.same_as' => ['nullable', 'string', 'max:1500'],
        'contact.editorial_email' => ['nullable', 'email', 'max:255'],
        'contact.corrections_email' => ['nullable', 'email', 'max:255'],
        'contact.tips_email' => ['nullable', 'email', 'max:255'],
        'contact.phone' => ['nullable', 'string', 'max:60'],
        'contact.editor_in_chief' => ['nullable', 'string', 'max:160'],
        'page.about' => ['nullable', 'string', 'max:20000'],
        'page.editorial_policy' => ['nullable', 'string', 'max:40000'],
        'page.privacy' => ['nullable', 'string', 'max:40000'],
        'page.corrections_policy' => ['nullable', 'string', 'max:10000'],
        'features.comments' => ['nullable', 'boolean'],
    ];

    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function edit(): View
    {
        Gate::authorize('settings.manage');
        $values = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $values[$key] = Setting::get($key);
        }

        return view('admin.settings', [
            'values' => $values,
            'logos' => Media::query()->where('status', Media::APPROVED)->latest()->limit(40)->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('settings.manage');

        $rules = [];
        foreach (self::FIELDS as $key => $rule) {
            $rules[str_replace('.', '__', $key)] = $rule;
        }
        $rules['publisher__logo_media_id'][] = Rule::exists('media', 'id')->where('status', Media::APPROVED);
        $data = $request->validate($rules);

        $changed = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $field = str_replace('.', '__', $key);
            $value = $key === 'features.comments' ? $request->boolean($field) : ($data[$field] ?? null);
            if (is_string($value)) {
                $value = trim($value);
            }
            if (Setting::get($key) !== $value) {
                Setting::put($key, $value, $request->user()->id);
                $changed[] = $key;
            }
        }

        if ($changed !== []) {
            $this->audit->record('settings.updated', 'Publisher settings', ['keys' => implode(',', $changed)]);
            $this->cache->bump();
        }

        return back()->with('message', $changed === [] ? 'No changes.' : 'Settings saved.');
    }
}
