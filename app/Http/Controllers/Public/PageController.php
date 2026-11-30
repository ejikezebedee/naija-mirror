<?php

namespace App\Http\Controllers\Public;

use App\Models\Correction;
use App\Models\Setting;
use App\Services\Content\ContentRenderer;
use Illuminate\View\View;

/**
 * Publisher pages. Their text is entered and approved by the publisher in the newsroom
 * (Publisher settings). Until then each page states plainly that it is incomplete.
 */
class PageController
{
    public function __construct(private readonly ContentRenderer $renderer) {}

    public function about(): View
    {
        return $this->page('About The Naija Mirror', 'page.about', 'The Naija Mirror is a digital publication covering Nigeria, Africa and the world.');
    }

    public function policy(): View
    {
        return $this->page('Editorial policy', 'page.editorial_policy', 'We distinguish reporting, analysis and opinion, cite our sources, and correct errors transparently.');
    }

    public function privacy(): View
    {
        return $this->page('Privacy notice', 'page.privacy', 'This notice explains what personal data the site processes.');
    }

    public function contact(): View
    {
        return view('pages.contact', [
            'contacts' => [
                'Editor-in-chief' => Setting::get('contact.editor_in_chief'),
                'Editorial enquiries' => Setting::get('contact.editorial_email'),
                'Corrections' => Setting::get('contact.corrections_email'),
                'News tips' => Setting::get('contact.tips_email'),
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
            'policy' => ($text = Setting::get('page.corrections_policy')) ? $this->renderer->render($text) : null,
            'corrections' => Correction::query()->with('article')
                ->whereHas('article', fn ($q) => $q->visible())
                ->latest('published_at')->paginate(30),
        ]);
    }

    private function page(string $title, string $key, string $summary): View
    {
        $text = Setting::get($key);

        return view('pages.static', [
            'title' => $title,
            'summary' => $summary,
            'html' => $text ? $this->renderer->render($text) : null,
        ]);
    }
}
