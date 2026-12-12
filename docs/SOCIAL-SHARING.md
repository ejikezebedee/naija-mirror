# Link previews and short share links

Owner's request (2026-12-12, verbatim): "make sure that if our news platform links is been shared in any social media it should display our site and try to reduce the length of the URL".

## What a shared link shows

Every public page renders `resources/views/partials/social-meta.blade.php` (included once from `layouts/public.blade.php`):

- `og:site_name` (The Naija Mirror), `og:locale`, `og:title`, `og:description`, `og:type`, `og:url`. `og:url` is always the page's canonical address.
- `og:image` with `og:image:secure_url` (https only), `og:image:type`, `og:image:width`, `og:image:height` and `og:image:alt`.
- `twitter:card` (`summary_large_image`), `twitter:title`, `twitter:description`, `twitter:image` and `twitter:image:alt`. `twitter:site` appears only when `SITE_TWITTER_HANDLE` (`config('site.twitter_handle')`) holds a valid X handle. It is empty until the owner names the account.
- Stories also have `article:published_time`, `article:modified_time`, `article:section`, `article:author` (the author's page) and one `article:tag` per topic.

Which picture is used (`App\Support\ShareImage`):

1. A story uses `Article::imageUrl(1200)`. The media pipeline already makes a 1200-pixel-wide copy of every photo whose original is at least that wide. Narrower photos use their largest copy. Width and height come from the stored derivative list, so they are exact. Existing photos did not need to be processed again.
2. If that address is not a JPEG, PNG, WebP or GIF (the legacy SVG drawings, for example), or the story has no picture, the branded card `public/brand/og-default.jpg` (1200x630) is used. Link previews cannot show SVG.
3. All other pages (home, sections, `/politics`, `/autonomist-movements`, author pages, static pages) use the branded card.

**How the covers fallback plugs in** (branch `feature/newsroom-covers`): `ShareImage` only calls `Article::imageUrl()`. When that method starts returning a branded card for stories without a photo, link previews use it with no other change. A raster file under `public/` gets its real size from the file. For a file elsewhere, width and height are left out and the platforms measure the picture themselves.

## Short share links

`https://thenaijamirror.com/s/<code>` (`App\Support\ShortLink`, `ShortLinkController`). The code is the story's number written in base 36, for example `/s/3uw`, about 32 characters instead of 77 to 112.

- Forwards with a 301 to the story's `/news/` address. That address stays the canonical one, so search engines keep indexing the long address.
- Only published, visible stories forward. Drafts, scheduled or embargoed stories, archived stories, unknown codes and other spellings of a code (a leading zero, capital letters) all get the same 404.
- The destination is always this site's own story route, so it is not an open redirect. The query string is dropped.
- Sent without a session cookie, with `X-Robots-Tag: noindex` and `Cache-Control: public, max-age=3600`. The lookup is cached for 1 to 5 minutes.
- Not in any sitemap and not blocked in `robots.txt`, so link-preview robots can follow it to the story.

The share bar on a story (`partials/share.blade.php`) puts the short link into WhatsApp, X, Telegram, email, "Copy short link" and the phone's own share menu. It also shows the short link as text, so readers without JavaScript can copy it. Facebook and LinkedIn get the canonical address directly, because they show a card and not the address. The copy and native-share buttons stay hidden until `site.js` finds clipboard or Web Share support. No third-party script loads.

## Shorter addresses for new stories

Automatic slugs for new stories keep at most 8 words and 60 characters, without small filler words (`ArticleSlug::AUTO_WORDS`). A slug an editor types that is longer than 80 characters is now cut at the last whole word. Existing slugs never change: an automatic slug is made only when a story is created, and a stored slug (80 characters at most) comes back from `normalise()` unchanged.

## For the owner after release

Platforms keep their own copy of a preview for days. To refresh a story that was already shared, paste its address into the Facebook Sharing Debugger, LinkedIn Post Inspector, or Telegram's @WebpageBot. These are external tools, so the owner does this; the agent does not use them.

## Not done or not verified

- No 1200x630 crop is made of each photo, so platforms crop non-1.91:1 photos from the centre. A crop would need new image processing.
- I have not checked in Facebook's debugger whether Facebook accepts `og:locale` `en_NG`; it is unchanged.
- There is no `twitter:site` until the owner names the X account.
- `/s/` is a new public address pattern. The owner should approve it before release.
