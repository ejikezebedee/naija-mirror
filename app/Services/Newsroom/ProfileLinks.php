<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;
use App\Models\User;

/**
 * A staff member's profile links (shown as links on /authors/{slug} and as the profile's sameAs) never lead to a
 * movement's website or to the page of a source a story shows unlinked (MV-10; follow-up review of PR 62). A profile
 * belongs to no one story, so the check is the site's: the known list and every website marked as a movement's on any
 * story, and the unlinked sources of every story on the same website. Checked when the profile is saved, and again when
 * it is shown, because a website can be marked later.
 */
final class ProfileLinks
{
    /** The site's movement addresses, as ReaderText reads them (no story's unlinked pages: unlinkedPage() checks those). */
    public static function reader(): ReaderText
    {
        $marked = ArticleSource::query()->where('on_movement_site', true)->whereNotNull('url')->get();

        return new ReaderText(ArticleSource::readerAddresses(ArticleSource::movementDomainsIn($marked)), []);
    }

    /**
     * Why a link may not be shown, as staff are told it, or null when it may: its name or address names a movement's
     * website (anywhere in its address, as PublicCopy::namedInAddress reads it), or it is the page of a source readers see
     * unlinked on some story.
     */
    public static function problem(string $url, string $label, ?ReaderText $reader = null): ?string
    {
        $reader ??= self::reader();
        if ($label !== '' && ($named = $reader->named($label)) !== null) {
            return 'its name names '.$reader->label($named);
        }
        if (! $reader->mayLink($url)) {
            $named = $reader->named($url);

            return 'it names '.($named !== null ? $reader->label($named) : 'a movement\'s website in its path, query or name');
        }
        if (($page = self::unlinkedPage($url)) !== null) {
            return 'it is the address of a source readers see unlinked on one of our stories ('.$page.')';
        }

        return null;
    }

    /**
     * The links of a profile readers may see, each as saved.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function shown(User $user): array
    {
        $links = [];
        $reader = null;
        // As stored (JSON): each link is read for what it holds, whatever wrote it.
        $stored = $user->getAttribute('profile_links');
        foreach (is_array($stored) ? $stored : [] as $link) {
            $url = is_array($link) && is_string($link['url'] ?? null) ? $link['url'] : '';
            $label = is_array($link) && is_string($link['label'] ?? null) ? $link['label'] : '';
            if ($url === '' || self::problem($url, $label, $reader ??= self::reader()) !== null) {
                continue;
            }
            $links[] = ['label' => $label, 'url' => $url];
        }

        return $links;
    }

    /**
     * The written form of $url when it is, in any of its forms (ReaderText::pagesOf), the page of a source some story shows
     * unlinked; null otherwise. Only the stories with a source on one of the link's websites are read.
     */
    private static function unlinkedPage(string $url): ?string
    {
        $pages = ReaderText::pagesOf($url);
        if ($pages === []) {
            return null;
        }
        $domains = [];
        foreach ($pages as $page) {
            $host = (string) strtok($page, '/?');
            $domains[] = RegistrableDomain::of($host) ?? $host;
        }
        $articleIds = ArticleSource::query()
            ->where(function ($query) use ($domains) {
                foreach (array_unique($domains) as $domain) {
                    $query->orWhere('url', 'like', '%'.addcslashes($domain, '%_\\').'%');
                }
            })
            ->distinct()->limit(500)->pluck('article_id');
        foreach (ArticleSource::query()->whereIn('article_id', $articleIds)->get()->groupBy('article_id') as $sources) {
            if (ArticleSource::onUnlinkedPage($url, $sources, ArticleSource::movementDomainsIn($sources))) {
                return $pages[0];
            }
        }

        return null;
    }
}
