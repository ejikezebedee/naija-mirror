# Link previews and short share links

Owner's request (2026-12-12, verbatim): "make sure that if our news platform links is been shared in any social media it should display our site and try to reduce the length of the URL".

## What a shared link shows

Every public page renders `resources/views/partials/social-meta.blade.php` (included once from `layouts/public.blade.php`):

- `og:site_name` (The Naija Mirror), `og:locale`, `og:title`, `og:description`, `og:type`, `og:url`. `og:url` is always the page's canonical address.
- `og:image` with `og:image:secure_url` (https only), `og:image:type`, `og:image:width`, `og:image:height` and `og:image:alt`.
- `twitter:card` (`summary_large_image`), `twitter:title`, `twitter:description`, `twitter:image` and `twitter:image:alt`. `twitter:site` appears only when `SITE_TWITTER_HANDLE` (`config('site.twitter_handle')`) holds a valid X handle. It is empty until the owner names the account.
- Stories also have `article:published_time`, `article:modified_time`, `article:section`, `article:author` (the author's page) and one `article:tag` per topic.

Which picture is used (`App\Support\ShareImage`):

1. A story uses its own picture at 1200 wide (`ShareImage::storyImageUrl()`: `Article::ownImageUrl(1200)` when the model has it, else `Article::imageUrl(1200)`, which on `main` is the story's own picture). The media pipeline already makes a 1200-pixel-wide copy of every photo whose original is at least that wide. Narrower photos use their largest copy. Width and height come from the stored derivative list, so they are exact. Existing photos did not need to be processed again.
   In a link preview a photo above 300 KB gives way to its next smaller copy, because chat apps leave out heavy pictures; feeds keep the full width.
2. If that address is not a JPEG, PNG, WebP or GIF (the legacy SVG drawings, for example), or the story has no picture, the story's headline card is used: section, headline and logo as a 1200x630 JPEG at `/share-cards/<code>-<fingerprint>.jpg` (`App\Support\ShareCard`). Link previews cannot show SVG. A story that may not have one (not public, retracted, noindexed, or with letters the font cannot draw) uses the branded card `public/brand/og-default.jpg` (1200x630).
3. All other pages (home, sections, `/politics`, `/autonomist-movements`, author pages, static pages) use the branded card.

**How this fits the covers branch** (`feature/newsroom-covers`, commit 7a0dd40): that branch makes `Article::imageUrl()` fall back to a section card, `/cards/<section>.svg` (an SVG drawn by `BrandCardController`, not a file in `public/`), and adds `Article::ownImageUrl()` for the story's own picture. It rules that social metadata uses only `ownImageUrl()`, so a section card is never offered as the story's picture. `ShareImage` already follows that rule: it calls `ownImageUrl()` whenever the model has it. So after both branches merge, a story without a photo shares its headline card (since 2026-12-22; before that `og-default.jpg`), not the section card. This is on purpose: the section card is an SVG, which previews cannot show. Once the covers branch is merged, `storyImageUrl()` can simply call `ownImageUrl(1200)`.

**Merge note:** both branches edit the top of `resources/views/article.blade.php` (lines 10 to 14), and `git merge-tree` reports a conflict there and in `CHANGELOG.md`. Resolve the article view by keeping this branch's side: the `@php($shareImage = ...)` line and the `@section('social')` block, and dropping the covers branch's `@if($article->ownImageUrl()) @section('ogimage') ... @endif` block. If that old `ogimage` block is kept, `partials/social-meta.blade.php` takes its `@hasSection('ogimage')` branch, and photo stories lose `og:image:type`, `og:image:width`, `og:image:height`, `og:image:secure_url` and `twitter:image`. `SocialShareTest` fails in that case. Keep the covers branch's caption change further down the file.

## Short share links

`https://thenaijamirror.com/s/<code>` (`App\Support\ShortLink`, `ShortLinkController`). The code is the story's number written in base 36, for example `/s/3uw`, about 32 characters instead of 77 to 112.

- Readers of chat apps and social networks (`BotDetector::isLinkPreview`: WhatsApp, Facebook, Telegram, X, LinkedIn, Slack, Discord and others) are not forwarded: they get a small page with the story's own preview tags at once. If a caching proxy is ever put in front, it must keep `Vary: User-Agent` apart.
- Everyone else is forwarded with a 301 to the story's `/news/` address. That address stays the canonical one, so search engines keep indexing the long address.
- Only published, visible stories forward. Drafts, scheduled or embargoed stories, archived stories, unknown codes and other spellings of a code (a leading zero, capital letters) all get the same 404.
- The destination is always this site's own story route, so it is not an open redirect. The query string is dropped.
- Sent without a session cookie, with `X-Robots-Tag: noindex` and `Cache-Control: public, max-age=3600`.
- Rate limited: 300 requests a minute per reader address (IPv6 per /64), the same allowance as the reader-analytics beacon, because many mobile readers share one carrier address (`short-links` limiter in `AppServiceProvider`). More than that gets a 429.
- The lookup is cached for 1 to 5 minutes, but only for story numbers up to the highest visible one. A made-up code above that number gets a 404 without writing anything to the cache. Visitors therefore cannot fill Redis (512 MB, `noeviction`) with entries for codes that do not exist. A story that becomes visible only because its embargo time passes can take up to about a minute to get a working short link; publishing and scheduled publishing reset the cache at once.
- Not in any sitemap and not blocked in `robots.txt`, so link-preview robots can follow it to the story.

The share bar on a story (`partials/share.blade.php`) puts the headline, the summary and the short link into WhatsApp and "Copy for WhatsApp" (since 2026-12-25; a retracted story says "Retracted:" and gives no summary), and the short link into X, Telegram, email, "Copy short link" and the phone's own share menu. It also shows the short link as text, so readers without JavaScript can copy it. Facebook and LinkedIn get the canonical address directly, because they show a card and not the address. The copy and native-share buttons stay hidden until `site.js` finds clipboard or Web Share support. No third-party script loads.

## Story addresses (slugs) are unchanged

The short `/s/` link is how this branch shortens shared addresses. The rules that make each story's canonical `/news/` address (`ArticleSlug`) are unchanged: at most 60 characters, without small filler words, and typed slugs are cut at 80 characters. Changing those rules would change the canonical address of every new story. That is an indexing decision, so it needs the owner's approval. The 2026-12-05 migration also replays these rules (`shortenExistingSlugs()`), so changing them would make that migration give different addresses if it were ever run again. `SocialShareTest::test_slug_rules_are_unchanged_so_the_2026_12_05_migration_stays_reproducible` pins the current rules.

Proposal for the owner, not built: automatic slugs for new stories could keep at most 8 words. That would make long new `/news/` addresses shorter, and existing addresses would stay as they are. If the owner approves it, the 2026-12-05 migration must first get its own frozen copy of today's rules.

## For the owner after release

Platforms keep their own copy of a preview for days. To refresh a story that was already shared, paste its address into the Facebook Sharing Debugger, LinkedIn Post Inspector, or Telegram's @WebpageBot. These are external tools, so the owner does this; the agent does not use them.

## Not done or not verified

- No 1200x630 crop is made of each photo, so platforms crop non-1.91:1 photos from the centre. A crop would need new image processing.
- I have not checked in Facebook's debugger whether Facebook accepts `og:locale` `en_NG`; it is unchanged.
- There is no `twitter:site` until the owner names the X account.
- `/s/` is a new public address pattern. The owner should approve it before release.
