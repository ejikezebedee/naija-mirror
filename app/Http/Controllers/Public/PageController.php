<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\Correction;
use App\Models\Enquiry;
use App\Models\Setting;
use App\Services\Shop\Care\Tickets;
use App\Services\Newsroom\StaffPageText;
use App\Models\User;
use App\Services\Content\ContentRenderer;
use App\Support\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;
use Throwable;

/**
 * Publisher pages. Their text is edited in the newsroom (Publisher settings, with revision history);
 * the standard texts are installed into empty settings by the 2026_12_03 migration.
 */
class PageController
{
    public function __construct(private readonly ContentRenderer $renderer) {}

    public function about(): View
    {
        return $this->page('About The Naija Mirror', 'page.about', 'The Naija Mirror is a digital news and media publication covering Nigeria, Africa and the wider world.', extra: [
            'masthead' => $this->masthead(),
            'photo' => \App\Support\Rooms::aboutPhoto(),
            'headline' => Setting::get('about.headline'),
        ], view: 'pages.about');
    }

    /**
     * Who runs the site, built only from records that exist (audit of 2026-12-13, P1 item 5): the publisher and
     * editor-in-chief as entered in Publisher settings, the journalists and desks with published stories (their public
     * profiles, with job titles as entered), and the corrections and contact routes. Nobody is invented: an empty
     * setting is left out, never filled with a placeholder.
     *
     * @return array{publisher: ?string, address: ?string, founded: ?string, editor: ?string, people: list<User>, desks: list<User>, contacts: array<string, string>}
     */
    private function masthead(): array
    {
        $profiles = User::query()->with('profileUser')->where('is_active', true)
            ->whereIn('id', Article::query()->visible()->bylined()->select('user_id'))->orderBy('name')->get()
            ->map(fn (User $user) => $user->publicProfile())->unique('id')->values();

        return [
            'publisher' => Setting::get('publisher.legal_name') ?: null,
            'address' => Setting::get('publisher.address') ?: null,
            'founded' => Setting::get('publisher.founding_year') ? (string) Setting::get('publisher.founding_year') : null,
            'editor' => Setting::get('contact.editor_in_chief') ?: null,
            'people' => $profiles->reject(fn (User $user) => $user->is_system)->values()->all(),
            'desks' => $profiles->filter(fn (User $user) => $user->is_system)->values()->all(),
            'contacts' => array_filter([
                'Editorial enquiries' => (string) Setting::get('contact.editorial_email'),
                'Corrections' => (string) Setting::get('contact.corrections_email'),
                'News tips' => (string) Setting::get('contact.tips_email'),
            ], fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false),
        ];
    }

    public function policy(): View
    {
        return $this->page('Editorial policy', 'page.editorial_policy', 'The standards of accuracy, fairness, independence and accountability that guide our journalism.');
    }

    /**
     * The part about the shop asks the shop's tables what to tell. When they cannot be read, the rest of the page still
     * opens and says so, and nobody keeps it that way. It is made before the page: a part that fails in the middle of a page
     * takes the whole page with it.
     */
    public function privacy(): Response
    {
        $shop = '';
        $missing = false;
        try {
            $shop = Shop::enabled() ? view('pages.partials.shop-privacy')->render() : '';
        } catch (Throwable $e) {
            report($e);
            $missing = true;
        }
        $page = $this->page('Privacy notice', 'page.privacy', 'What personal information this website processes, why, for how long, and your rights.', 'pages.privacy', [
            'controller' => [
                'name' => Setting::get('publisher.legal_name'),
                'address' => Setting::get('publisher.address'),
                'registration' => Setting::get('publisher.registration'),
                'email' => Setting::get('contact.privacy_email'),
            ],
            'shop' => new HtmlString($shop),
            'shopMissing' => $missing,
        ]);

        return response($page, headers: $missing ? ['Cache-Control' => 'no-store'] : []);
    }

    public function contact(Request $request): View
    {
        $category = $request->query('category');
        $categories = Enquiry::CATEGORIES + (Tickets::isOpen() ? ['order' => 'An order in our shop'] : []);

        return view('pages.contact', [
            'categories' => $categories,
            'category' => is_string($category) && array_key_exists($category, $categories) ? $category : null,
            'contacts' => [
                'Editor-in-chief' => Setting::get('contact.editor_in_chief'),
                'Editorial enquiries' => Setting::get('contact.editorial_email'),
                'Corrections' => Setting::get('contact.corrections_email'),
                'News tips' => Setting::get('contact.tips_email'),
                'Privacy' => Setting::get('contact.privacy_email'),
                'Telephone' => Setting::get('contact.phone'),
            ],
            'publisher' => [
                'name' => Setting::get('publisher.legal_name'),
                'address' => Setting::get('publisher.address'),
                'registration' => Setting::get('publisher.registration'),
            ],
        ]);
    }

    public function corrections(): View
    {
        return view('pages.corrections', [
            'policy' => ($text = Setting::get('page.corrections_policy')) ? StaffPageText::forReaders($this->renderer->render($text)) : null,
            'updated' => Setting::lastChange('page.corrections_policy')?->updated_at,
            'corrections' => Correction::query()->with('article.sourceRecords')
                ->whereHas('article', fn ($q) => $q->visible())
                ->latest('published_at')->paginate(30),
        ]);
    }

    /**
     * Cookie settings. Lists what the site really uses; the analytics choice only appears when an
     * analytics tag is configured, so there are never switches for technologies that do not exist.
     */
    public function cookies(): View
    {
        return view('pages.cookies', [
            'analytics' => filled(config('services.ga4_measurement_id')),
            'sessionCookie' => (string) config('session.cookie'),
            'sessionMinutes' => (int) config('session.lifetime'),
        ]);
    }

    private function page(string $title, string $key, string $summary, string $view = 'pages.static', array $extra = []): View
    {
        $text = Setting::get($key);

        return view($view, [
            'title' => $title,
            'summary' => $summary,
            // MV-10: staff-typed text never links or shows a movement's website (StaffPageText).
            'html' => $text ? StaffPageText::forReaders($this->renderer->render($text)) : null,
            'updated' => $text ? Setting::lastChange($key)?->updated_at : null,
        ] + $extra);
    }
}
