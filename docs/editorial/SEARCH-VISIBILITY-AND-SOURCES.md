# Search visibility, distribution and traceable sources (2026-12-13)

Owner instructions of 2026-12-13, as built on branch `claude/noindex-and-sources-24de9d`. Not deployed.

## 1. "Don't show in Google" is about search, not about readers

A story has one switch for search engines: **"Don't show in Google"** (in the editor, the `indexable` field). It now does
exactly this and nothing more:

| Where | Story shown in Google | Story marked "Don't show in Google" | Draft, in review, scheduled for later, embargoed, archived |
| --- | --- | --- | --- |
| The story's own page | `index,follow` | `noindex,nofollow` (search engines told not to list it) | not public (404, or 410 when archived) |
| `sitemap.xml` and its shards (`/sitemaps/...`) | listed | not listed | not listed |
| `news-sitemap.xml` (Google News) | listed while recent | not listed | not listed |
| `/feed-index.xml` (new: feed for search engines) | listed | not listed | not listed |
| `/feed.xml` (the reader feed) | listed | **listed** (changed today) | not listed |
| `/podcast/feed.xml` (the feed podcast apps such as Apple Podcasts and Spotify read) | listed | **listed** (changed today) | not listed |
| Related Reporting under other stories | shown | shown (unchanged) | not shown |
| Section and topic pages, home page, public API | shown | shown (unchanged) | not shown |

Before today, a story or podcast episode marked "Don't show in Google" also dropped out of the reader feed and the
podcast feed. It no longer does. No separate podcast feed for Google is added: Google finds episodes through the sitemap,
which keeps leaving out episodes marked "Don't show in Google".

`robots.txt` lists only `sitemap.xml` and `news-sitemap.xml`. Neither feed is listed there.

**Please check one thing in Google Search Console** (I cannot see your account): open *Indexing > Sitemaps* for
thenaijamirror.com. If `/feed.xml` (or `/rss.xml`) is in the list of submitted sitemaps, remove it. If you want a feed
there, submit `/feed-index.xml` instead: it lists only stories that may be shown in Google. `sitemap.xml` and
`news-sitemap.xml` should stay.

While the site is set not to be indexed (staging), both feeds stay empty, as before.

## 2. Proposal, not built: a separate "Unlisted" control

If you ever need a story that people can open by its link but that the site does not advertise, that is a different
need from "Don't show in Google", and it should be a separate switch. Proposal:

* **Name in the editor:** "Unlisted: only people with the link can find it".
* **What it does:** the story is published and opens normally from its address. It is left out of the home page, section,
  topic, country and author pages, search on the site, Related Reporting, both feeds, every sitemap, the news sitemap,
  the public API lists (`/api/v1/articles`) and newsletters. Its page is always `noindex` (an unlisted story is never
  shown in Google, whatever the other switch says).
* **What it is not:** private. Anyone who has the link can read it and pass it on. For real privacy (sign-in or a secret
  link that can be withdrawn) a different feature would be needed.
* **How it would be built:** one new yes/no field on the story, a query rule `listed()` used by every listing above next
  to the existing `visible()` rule, tests that the story appears nowhere but its own address, and an entry in the audit log
  when the switch changes. No change to stories that already exist (they stay listed).

Nothing of this is built. Say the word if you want it.

## 3. Sources readers see as "not linked"

Your standing decision MV-10 stays: the site never links to a separatist or autonomist movement's website, and never
shows its address. What changed is what readers see instead, so they can find the source themselves.

**Before** (what you saw on the sampled story):

```html
<li>
    Statement by IPOB (not linked), 11 Dec 2026: Statement on the Enugu arrests
</li>
```

**After:**

```html
<li class="source-unlinked">
    Statement by IPOB on its own website, published 11 Dec 2026: “Statement on the Enugu arrests” (not linked)
    <span class="source-copy">Public copy: <a href="https://www.ohchr.org/en/statements/2026/12/enugu" rel="noopener">ohchr.org</a></span>
    <span class="source-note">Why it is not linked: we do not link to the websites or statements of separatist and autonomist movements. The details above are given so you can find it yourself.</span>
</li>
```

(The "Public copy" line appears only when there is one; the address above is an example.)

What each part is:

* **Who and where:** "Statement by IPOB on its own website". When an independent outlet republished the statement, it
  says "Statement by IPOB, as carried by Vanguard". Another page on a website run by a movement says, for example,
  "Radio Biafra (Media report), on a website run by a movement". The attribution ("Statement by IPOB") is unchanged, so a
  disputed allegation stays credited to the movement.
* **Date** when it is recorded, and the **title** in quotation marks.
* **Why it is not linked**, in one plain sentence.
* **A public copy**, only when there is a dependable one: another website's page carrying the same words (an official
  body, a court or UN document, an independent outlet quoting the statement).

**Why the movement's web address is not shown, not even as plain text:** your decision of 2026-12-12 says the statement's
"address is kept on the server only and appears nowhere in the page". Writing the domain as text would show the address in
another form and lets a reader type it in, which is the same as a link for the risk you accepted. The publisher, the
title and the date are enough to search for it.

### Where a public copy comes from, and how it is checked

* **From the newsroom:** a reporter may add `"public_url"` to a movement statement source. It is optional; nothing new is
  required, and a story is never refused because of it. The server opens the page when the story is checked. It is shown
  only if the statement's quoted words are on that page word for word, the page is on another website than the statement,
  and it is not a movement's website, an archive copy or a proxy. Otherwise it is quietly left out, and the reporter gets a
  note.
* **From your staff:** the "Add a source" form in the editor has three new optional fields: *Published on*, *Carried by*
  and *Public copy*. The form refuses a public copy on a movement's website or on the source's own website.
* **Marking a movement's website from the editor.** The "Add a source" form has a box, "This source is on a movement's
  own website". Tick it for a page on a website a movement runs (its radio, news or blog site). The box is refused on the
  website of a known independent news outlet (the BBC, Reuters, Premium Times, Vanguard and every confirmed outlet in the
  newsroom's outlet list), so a slip never tells readers such an outlet is run by a movement.
* **Marks that follow from the rules can never be removed.** The form marks a source by itself in two cases: a movement
  statement on a website on the known list, and a *media report* or *other* source whose publisher names a movement
  ("Radio Biafra"), because for those the publisher is the website's own name. The newsroom marks a source whose outlet
  names a movement. Interviews, documents, official records and datasets are not marked by a name, because there the
  publisher may be the person interviewed or quoted. A name never marks a known independent outlet's website: a BBC page
  with "Nnamdi Kanu" as publisher is shown unlinked itself, but the BBC is not marked and its other pages stay links.
  The source list shows "On a movement's own website: never linked", with "(by rule)" or "(marked by staff)". Staff can
  mark any other source there. They can remove only a mark staff added, and only before the story is approved or
  public; a mark that follows from the rules stays. Every change is recorded in the audit log and the story's history.
* **Checked again when shown:** if a website is later added to the list of movement websites, any public copy on it stops
  being shown at once.
* **Never a way round the rule:** a public copy is refused when its website name uses look-alike or international letters
  (for example a full-width "ｉｐｏｂ.org", which a browser would open as ipob.org), when it is a link shortener or redirector
  (bit.ly, ow.ly, t.co and others), when a movement's address appears in the rest of the address ("?ref=ipob.org"), or
  when it is on a website the story's own sources show to be a movement's.
* **One rule for "run by a movement".** A website counts as a movement's when it is on the known list, or when one of
  the story's sources is marked as being on it (by rule or by staff). Either way the whole website is kept unlinked,
  with every part of it: "Radio Biafra" on www.biafra-voice.net also keeps news.biafra-voice.net and m.biafra-voice.net
  unlinked, and one on radio.biafra-free.net keeps biafra-free.net unlinked. On a platform where each site has its own
  name, only that site counts: radiobiafra.medium.com or biafranews.substack.com, never Medium or Substack (Blogspot's
  country addresses, such as radiobiafra.blogspot.com.ng, count as the same site). On a website everyone shares
  (Facebook, YouTube, X, Telegram, Apple Podcasts, Vimeo, Mixlr, Zeno.fm, Rumble, Dailymotion, Patreon, Linktree and
  similar) or a known independent outlet, a mark covers nothing. A name a person types for an interview or a document
  never makes a website the movement's. The same rule decides which of the story's sources are shown unlinked, which
  public copies the editor form accepts and which the page shows: every page of such a website is unlinked, whatever
  publisher name it carries.
* **What readers are told.** "on a website run by a movement" appears only when that is known: the website is on the
  known list, or it is the exact website name of a source named for a movement (its outlet or, for a media report or
  other source, its publisher names one). Other parts of that website, and pages unlinked only because staff marked
  their website, get the plain "(not linked)" with no claim. Unlinking more is safe; telling readers something false is
  not. A source whose own publisher names a movement is shown unlinked itself.
* A public copy is also refused when a movement's address is written anywhere in another website's name
  ("ipob.org.example-mirror.com", "ipob.org.com", "ipob.org.com.ng"). One exception keeps real websites usable: a name
  that is a movement's address plus one country ending, such as Angola's cabinda.org.ao next to cabinda.org, is a
  different website and is judged on its own.
* **"Carried by"** typed by staff gets the same checks as an outlet name sent by the newsroom: plain text only, no web
  address, no movement's address, at most 10 words, and not the name of a movement.

## 4. Technical notes

* Podcast feed: `PodcastController::feed` now lists every public episode with audio (`Podcast::episodes()`, which uses
  `Article::visible()`), without the `indexable` filter.
* Reader feed: `FeedController::feed` now uses `Article::visible()`; the new `/feed-index.xml`
  (`FeedController::feedForSearch`, route `feed.search`) uses `Article::indexable()`. Sitemaps and the news sitemap are
  unchanged (`Article::indexable()`).
* New additive migration `2026_12_13_002000_article_sources_public_copy`: `article_sources.outlet` and
  `article_sources.public_url`, both nullable. Rollback: `php artisan migrate:rollback --step=1` drops them; the page then
  shows sources as today minus the new lines.
* Rules for a public copy: `App\Services\Newsroom\PublicCopy::problem`. Newsroom check: `EditorialGates::publicCopyGrounding`
  (result in G1's grounding under `public_url:<source id>`, never a refusal reason). Publishing: `NewsroomPublisher` keeps
  the copy only when that result is `found`. Reader wording: `ArticleSource::unlinkedOrigin`, `publicCopyUrl`.
* The approval hash (`Article::currentContentHash`) includes the carrying outlet and the public copy only when present, so
  existing stories keep the hash they had. The movement-website mark (`article_sources.on_movement_site`) is not part of
  the hash, so existing approvals stay valid; instead the admin action `ArticleExtrasController::markSourceMovementSite`
  (route `admin.sources.movement-site`, `PATCH /admin/sources/{source}/movement-site`, policy `manageSources`) refuses to
  clear it once the story is approved or public. The form's own marking: `ArticleExtrasController::movementSiteMark`.
  Which website a mark keeps unlinked: `ArticleSource::movementSiteOf` (the registrable domain and its subdomains; one
  site under `PLATFORM_ROOTS`; nothing on `WHOLE_HOST_PLATFORMS` or `IndependentOutlets`). Where readers are told it is
  a movement's: `ArticleSource::claimHostOf` (exact host). Host comparison: `RegistrableDomain::normalHost`. Who set a mark: `article_sources.movement_mark_by` ("staff", or null for a rule mark;
  migration `2026_12_14_000100_article_sources_movement_mark_by`, rollback drops the column). Rule marks:
  `ArticleSource::markedByRule`; wording: `ArticleSource::movementNamedHostsIn`; outlets a staff mark is refused on:
  `App\Services\Newsroom\IndependentOutlets`.
* Tests: `tests/Feature/SearchVisibilityTest.php`, `tests/Feature/TraceableSourcesTest.php`, two new tests in
  `tests/Feature/Newsroom/MovementsDeskTest.php`, one in `tests/Feature/PodcastTest.php`, and updated expectations in `SearchSignalsTest`,
  `DisclosureAndSourcesTest` and `MovementsDeskTest`.
