<?php

namespace App\Support;

use App\Models\Media;
use App\Models\Setting;
use App\Models\Storyteller;
use App\Models\StorytellerStory;
use App\Services\Content\Renderers\MediaImageRenderer;
use App\Services\ContentCache;
use App\Services\Seo\SchemaBuilder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The Storytellers room: whether it and its form are open, and what the rest of the site shows of it. News pages ask
 * here, so a fault of this room closes the room there and never the page (as Rooms::shopOpen does).
 */
final class StoryRoom
{
    /** The form's own address, so no person can have it. */
    public const FORM_SLUG = 'tell-us-your-story';

    /** The room's switch in Publisher settings; on unless it was switched off. */
    public static function enabled(): bool
    {
        return (bool) Setting::get('features.storytellers', true) && Tables::ready('storyteller_stories');
    }

    /** The form's own switch; without the room there is no form. */
    public static function formOpen(): bool
    {
        return rescue(fn () => (bool) Setting::get('features.storytellers_form', true) && self::enabled(), false);
    }

    /** Whether the menus lead here: only once there is a story to read. */
    public static function open(): bool
    {
        return self::newest() !== null;
    }

    /**
     * The newest story for the front page. Plain values only, so they can be kept.
     *
     * @return array{title: string, url: string, teller: string, place: string, kind: string, teaser: string, picture: ?string}|null
     */
    public static function newest(): ?array
    {
        // An empty list and not null: null is never kept, and an empty room would then ask the database on every page.
        return rescue(fn () => self::enabled() ? app(ContentCache::class)->remember('storytellers-newest', function (): array {
            $story = StorytellerStory::visible()->first();

            return $story === null ? [] : ['title' => $story->title, 'url' => $story->url(), 'teller' => $story->teller(), 'place' => $story->tellerPlace(),
                'kind' => $story->kindLabel(), 'teaser' => $story->teaser(),
                'picture' => $story->photo() ? (string) MediaImageRenderer::picture($story->photo(), (string) $story->picture_alt, '(min-width: 900px) 460px, calc(100vw - 32px)') : null];
        }, 60, 300) : [], []) ?: null;
    }

    /** What WhatsApp, X and the others show with a link to this story: its picture, else a card with its title. */
    public static function shareImage(StorytellerStory $story): ShareImage
    {
        $photo = $story->photo();
        if ($photo !== null) {
            return self::lightPicture($photo, (string) $story->picture_alt);
        }

        return self::hasCard($story)
            ? new ShareImage(route('storytellers.card', ['story' => $story->id, 'version' => self::cardVersion($story)]), ShareCard::WIDTH, ShareCard::HEIGHT, 'image/jpeg',
                config('app.name').' text card (no photograph): '.ShareCard::clean($story->title))
            : ShareImage::default();
    }

    /** Chat apps leave out a heavy picture, so the largest copy below about 300 KB. */
    private static function lightPicture(Media $photo, string $alt): ShareImage
    {
        $disk = Storage::disk('public');
        foreach (array_reverse($photo->variantsFor('jpeg')) as $copy) {
            if ($copy['width'] <= 1200 && $disk->exists($copy['path']) && $disk->size($copy['path']) <= 300_000) {
                return new ShareImage(url($disk->url($copy['path'])), $copy['width'], $copy['height'], 'image/jpeg', $alt);
            }
        }

        return ShareImage::default();
    }

    /** Only when the font can draw every letter of it. */
    private static function hasCard(StorytellerStory $story): bool
    {
        return function_exists('imagettftext') && is_file(ShareCard::font())
            && preg_match('/^['.ShareCard::DRAWABLE.']+$/u', ShareCard::clean($story->title).self::cardLabel($story)) === 1;
    }

    /** @param  array<int, StorytellerStory>  $stories  @return array<string, mixed> */
    public static function listSchema(string $url, string $summary, array $stories): array
    {
        $data = self::schema()->webPage('CollectionPage', $url, 'Storytellers', $summary, self::crumbs());
        if ($stories !== []) {
            $data['@graph'][0]['mainEntity'] = ['@type' => 'ItemList', 'numberOfItems' => count($stories), 'itemListElement' => array_map(
                fn (StorytellerStory $story, int $n) => ['@type' => 'ListItem', 'position' => $n + 1, 'url' => $story->url()], array_values($stories), array_keys(array_values($stories)))];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public static function personSchema(Storyteller $person, string $summary): array
    {
        $data = self::schema()->webPage('ProfilePage', $person->url(), $person->name, $summary, self::crumbs([$person->name => $person->url()]), $person->updated_at);
        $data['@graph'][0]['mainEntity'] = array_filter(self::person($person) + ['description' => $person->about,
            'image' => $person->portrait?->isPublic() ? url((string) $person->portrait->url(800)) : null]);

        return $data;
    }

    /** An Article, on purpose never a news article: its author is the person, and we are only the publisher. @return array<string, mixed> */
    public static function storySchema(StorytellerStory $story): array
    {
        $url = $story->url();
        $data = self::schema()->webPage('WebPage', $url, $story->title, $story->teaser(), self::crumbs([$story->teller() => (string) $story->storyteller?->url(), $story->title => $url]), $story->updated_at);
        $data['@graph'][] = array_filter(['@type' => 'Article', '@id' => $url.'#story', 'mainEntityOfPage' => ['@id' => $url.'#webpage'], 'headline' => $story->title, 'description' => $story->teaser(),
            'articleSection' => 'Storytellers', 'genre' => $story->kindLabel(), 'inLanguage' => $story->language, 'author' => $story->storyteller === null ? null : self::person($story->storyteller),
            'datePublished' => $story->published_at?->toAtomString(), 'dateModified' => $story->updated_at?->toAtomString(),
            'image' => $story->photo() ? url((string) $story->photo()->url(1200)) : null, 'publisher' => ['@id' => url('/').'#publisher']]);

        return $data;
    }

    /** @return array<string, mixed> */
    private static function person(Storyteller $person): array
    {
        return array_filter(['@type' => 'Person', '@id' => $person->url().'#person', 'name' => $person->name, 'url' => $person->url(),
            'homeLocation' => $person->place ? ['@type' => 'Place', 'name' => $person->place] : null]);
    }

    /** @param  array<string, string>  $more  @return list<array{name: string, item: string}> */
    private static function crumbs(array $more = []): array
    {
        $crumbs = [['name' => 'Home', 'item' => route('home')], ['name' => 'Storytellers', 'item' => route('storytellers')]];
        foreach ($more as $name => $url) {
            $crumbs[] = ['name' => (string) $name, 'item' => $url];
        }

        return $crumbs;
    }

    private static function schema(): SchemaBuilder
    {
        return app(SchemaBuilder::class);
    }

    public static function cardLabel(StorytellerStory $story): string
    {
        return ShareCard::clean('Storytellers · '.Str::limit($story->teller(), 36, '…'));
    }

    public static function cardVersion(StorytellerStory $story): string
    {
        return substr(hash('sha256', 'story-1|'.self::cardLabel($story).'|'.ShareCard::clean($story->title)), 0, 12);
    }
}
