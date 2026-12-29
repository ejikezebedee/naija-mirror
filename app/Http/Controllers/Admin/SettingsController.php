<?php

namespace App\Http\Controllers\Admin;

use App\Models\Category;
use App\Models\Media;
use App\Models\Setting;
use App\Models\SettingRevision;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Support\PublisherPages;
use App\Support\Rooms;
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
        'publisher.legal_name' => ['nullable', 'string', 'max:200'],
        'publisher.address' => ['nullable', 'string', 'max:500'],
        'publisher.registration' => ['nullable', 'string', 'max:200'],
        'publisher.founding_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
        'publisher.logo_media_id' => ['nullable', 'integer'],
        'publisher.same_as' => ['nullable', 'string', 'max:1500'],
        'contact.editorial_email' => ['nullable', 'email', 'max:255'],
        'contact.corrections_email' => ['nullable', 'email', 'max:255'],
        'contact.tips_email' => ['nullable', 'email', 'max:255'],
        'contact.privacy_email' => ['nullable', 'email', 'max:255'],
        'notifications.enquiries_email' => ['nullable', 'email', 'max:255'],
        'contact.phone' => ['nullable', 'string', 'max:60'],
        'contact.editor_in_chief' => ['nullable', 'string', 'max:160'],
        'page.about' => ['nullable', 'string', 'max:20000'],
        'page.editorial_policy' => ['nullable', 'string', 'max:40000'],
        'page.privacy' => ['nullable', 'string', 'max:40000'],
        'page.corrections_policy' => ['nullable', 'string', 'max:10000'],
        'features.comments' => ['nullable', 'boolean'],
        'features.listen' => ['nullable', 'boolean'],
        'features.shop' => ['nullable', 'boolean'],
        'features.storytellers' => ['nullable', 'boolean'],
        'features.storytellers_form' => ['nullable', 'boolean'],
        'features.football' => ['nullable', 'boolean'],
        'social.youtube_url' => ['nullable', 'string', 'max:300'],
        'show.schedule' => ['nullable', 'string', 'max:2000'],
        'about.headline' => ['nullable', 'string', 'max:120'],
        'about.photo_media_id' => ['nullable', 'integer'],
        'home.sections' => ['nullable', 'string', 'max:1000'],
        'commercial.ads_txt' => ['nullable', 'string', 'max:5000'],
        'podcast.title' => ['nullable', 'string', 'max:150'],
        'podcast.description' => ['nullable', 'string', 'max:3500'],
        'podcast.artwork_media_id' => ['nullable', 'integer'],
        'podcast.owner_email' => ['nullable', 'email', 'max:255'],
    ];

    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function edit(): View
    {
        Gate::authorize('settings.manage');
        $values = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $values[$key] = Setting::get($key);
        }

        $changes = [];
        foreach (array_keys(PublisherPages::DEFAULTS) as $key) {
            $changes[$key] = [
                'setting' => Setting::lastChange($key),
                'revisions' => SettingRevision::query()->where('key', $key)->count(),
            ];
        }

        return view('admin.settings', [
            'values' => $values,
            'changes' => $changes,
            // The About picture stays in the list however old it is: a missing option would be saved as "None".
            'logos' => Media::query()->where('status', Media::APPROVED)->latest()->limit(40)->get()
                ->concat(array_filter([Rooms::aboutPhoto()]))->unique('id')->values(),
            // Podcast artwork must be square and large enough for Apple Podcasts (see App\Support\Podcast).
            'artworks' => Media::query()->where('status', Media::APPROVED)->whereColumn('width', 'height')->where('width', '>=', 1600)->latest()->limit(40)->get(),
        ]);
    }

    /** Earlier versions of one setting, newest first (read-only; restore by copying text back). */
    public function history(string $key): View
    {
        Gate::authorize('settings.manage');
        abort_unless(array_key_exists($key, self::FIELDS), 404);

        return view('admin.settings-history', [
            'key' => $key,
            'current' => Setting::lastChange($key),
            'revisions' => SettingRevision::query()->with('user:id,name')->where('key', $key)->latest('id')->paginate(20),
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
        $rules['podcast__artwork_media_id'][] = Rule::exists('media', 'id')->where('status', Media::APPROVED)->where(
            fn ($q) => $q->whereColumn('width', 'height')->where('width', '>=', 1600)
        );
        $rules['about__photo_media_id'][] = Rule::exists('media', 'id')->where('status', Media::APPROVED);
        $rules['social__youtube_url'][] = function (string $attribute, mixed $value, \Closure $fail) {
            if (! Rooms::isChannel(trim((string) $value))) {
                $fail('Paste the address of the YouTube channel page, for example https://www.youtube.com/@yourchannel');
            }
        };
        // Front-page blocks: every line must be an existing top-level section.
        $rules['home__sections'][] = function (string $attribute, mixed $value, \Closure $fail) {
            $slugs = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $value) ?: [])));
            $unknown = array_diff($slugs, Category::query()->whereNull('parent_id')->pluck('slug')->all());
            if ($unknown !== []) {
                $fail('Unknown section(s) for the front page: '.implode(', ', $unknown).'.');
            }
        };
        $data = $request->validate($rules, [
            'podcast__artwork_media_id.exists' => 'Podcast artwork must be an approved, square image of at least 1600 × 1600 pixels.',
        ]);

        $changed = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $field = str_replace('.', '__', $key);
            if ($key === 'features.shop' && ! $request->has($field)) {
                continue; // a form without the switch never closes the shop
            }
            if ($key === 'features.shop' && Rooms::shopEnabled() === $request->boolean($field)) {
                continue; // on is the default: nothing stored until it changes
            }
            if (in_array($key, ['features.listen', 'features.storytellers', 'features.storytellers_form', 'features.football'], true) && (! $request->has($field) || (bool) Setting::get($key, true) === $request->boolean($field))) {
                continue; // on is the default: nothing stored until it changes
            }
            $value = in_array($key, ['features.comments', 'features.listen', 'features.shop', 'features.storytellers', 'features.storytellers_form', 'features.football'], true) ? $request->boolean($field) : ($data[$field] ?? null);
            if (is_string($value)) {
                // Browsers send textarea line breaks as CRLF; stored texts use LF. Without this, every
                // save would look like a change to every multi-line text and create false revisions.
                $value = trim(str_replace("\r\n", "\n", $value));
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
