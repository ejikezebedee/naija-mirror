<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;
use App\Models\User;

/**
 * A staff member's profile links (shown as links on /authors/{slug} and as the profile's sameAs) never lead to a
 * movement's website or to the page of a source a story shows unlinked, and their names never name one (MV-10; reviews
 * of PR 64). A profile belongs to no one story, so the check is the site's (SiteUnlinkedPages): the known list and every
 * website marked as a movement's on any story, and every page any story shows unlinked, looked up by the link's own page
 * forms. Checked when the profile is saved, and again when it is shown, because a website can be marked later.
 */
final class ProfileLinks
{
    /**
     * The site's movement addresses, as ReaderText reads them, and the pages its stories show unlinked.
     *
     * @return array{0: ReaderText, 1: array<string, true>}
     */
    public static function site(): array
    {
        $site = SiteUnlinkedPages::get();

        return [new ReaderText(ArticleSource::readerAddresses($site['domains']), []), $site['pages']];
    }

    /**
     * What is wrong with a link, or null when it may be shown: its address names a movement's website (anywhere in it, as
     * PublicCopy::namedInAddress reads it) or is the page of a source readers see unlinked on some story; or else its name
     * names either. 'field' says which of the two staff must change.
     *
     * @param  array{0: ReaderText, 1: array<string, true>}|null  $site  site(), when the caller has it
     * @return array{field: 'url'|'label', why: string}|null
     */
    public static function problem(string $url, string $label, ?array $site = null): ?array
    {
        [$reader, $pages] = $site ?? self::site();
        if (! $reader->mayLink($url)) {
            $named = $reader->named($url);

            return ['field' => 'url', 'why' => 'it names '.($named !== null ? $reader->label($named) : 'a movement\'s website in its path, query or name')];
        }
        if (($page = self::unlinkedPageIn($url, $pages)) !== null) {
            return ['field' => 'url', 'why' => 'it is the address of a source readers see unlinked on one of our stories ('.$page.')'];
        }
        if ($label !== '' && ($named = $reader->named($label)) !== null) {
            return ['field' => 'label', 'why' => 'it names '.$reader->label($named)];
        }
        if ($label !== '' && ($page = self::unlinkedPageIn($label, $pages)) !== null) {
            return ['field' => 'label', 'why' => 'it names the address of a source readers see unlinked on one of our stories ('.$page.')'];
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
        $site = null;
        // As stored (JSON): each link is read for what it holds, whatever wrote it.
        $stored = $user->getAttribute('profile_links');
        foreach (is_array($stored) ? $stored : [] as $link) {
            $url = is_array($link) && is_string($link['url'] ?? null) ? $link['url'] : '';
            $label = is_array($link) && is_string($link['label'] ?? null) ? $link['label'] : '';
            if ($url === '' || self::problem($url, $label, $site ??= self::site()) !== null) {
                continue;
            }
            $links[] = ['label' => $label, 'url' => $url];
        }

        return $links;
    }

    /**
     * The first written form of a page in $text (a link, or its name; also once percent-decoded) that a story shows
     * unlinked, or null.
     *
     * @param  array<string, true>  $pages
     */
    private static function unlinkedPageIn(string $text, array $pages): ?string
    {
        $decoded = $text;
        for ($i = 0; $i < 3 && str_contains($decoded, '%'); $i++) {
            $decoded = rawurldecode($decoded);
        }
        foreach (array_unique([$text, $decoded]) as $form) {
            foreach (ReaderText::pagesNamedIn($form) as $page) {
                if (isset($pages[$page])) {
                    return $page;
                }
            }
        }

        return null;
    }
}
