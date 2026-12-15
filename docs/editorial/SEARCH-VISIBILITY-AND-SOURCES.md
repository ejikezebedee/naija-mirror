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
* **The editor asks; it never guesses from a name.** The "Add a source" form asks "Is this website run by a
  separatist or autonomist movement?" with two answers: "Yes, it is the movement's own website" and "No, it is an
  independent or official website". For a movement's statement, and for a source of any type whose publisher names a
  movement (for example "Radio Biafra"), the source cannot be saved until staff answer, unless the website is already on
  the known list, is a shared website (YouTube, Facebook and similar) or is a known independent news outlet. "Yes" marks the website: it is
  then never linked, not this page, not any other page of it, and no public copy on it, and readers are told it is run
  by a movement. "No" marks nothing: the source itself is still shown without a link, because its publisher names a
  movement, but other pages of that website stay links and readers are not told anything about who runs it. "Yes" is
  refused on a known independent news outlet's website (the BBC, Reuters, Premium Times, Vanguard and every confirmed
  outlet in the newsroom's outlet list). A page that only talks about a movement, such as a ministry, army or UN
  statement about it, is "No". When a source is refused, what staff typed stays in the "Add a source" form, and the
  story's own headline is never changed.
* **Which marks can be removed.** Marks that follow from the rules can never be removed: a website on the known list,
  the newsroom's mark (the newsroom marks a source when its outlet, the website's own name, names a movement), and a
  mark on a record from before staff were asked. Removing one could make a movement's website a link again. A
  staff "Yes" can be removed only before the story is approved or public; after that, add a correction. The source list
  shows "On a movement's own website: never linked", with "(by rule)" or "(marked by staff)". Every change is recorded
  in the audit log and the story's history.
* **No addresses in titles or names.** The title and "Publisher or originator" typed by staff are refused when they
  contain a movement's address (for example "Seen on ipob.org"), as "Carried by" already was.
* **Checked again when shown:** if a website is later added to the list of movement websites, any public copy on it stops
  being shown at once.
* **Never a way round the rule:** a public copy is refused when its website name uses look-alike or international letters
  (for example a full-width "ｉｐｏｂ.org", which a browser would open as ipob.org), when it is a link shortener or redirector
  (bit.ly, ow.ly, t.co and others), when a movement's address appears in the rest of the address ("?ref=ipob.org"), or
  when it is on a website the story's own sources show to be a movement's.
* **One rule for "run by a movement".** A website counts as a movement's when it is on the known list, or when one of
  the story's sources is marked as being on it (by the newsroom or by a staff "Yes"). Either way the whole website is kept
  unlinked, with every part of it: a mark on www.biafra-voice.net also keeps news.biafra-voice.net and
  m.biafra-voice.net unlinked, and one on radio.biafra-free.net keeps biafra-free.net unlinked. On a platform where each
  site has its own name, only that site counts: radiobiafra.medium.com or biafranews.substack.com, never Medium or
  Substack (Blogspot's country addresses, such as radiobiafra.blogspot.com.ng, count as the same site). On a website
  everyone shares (Facebook, YouTube, X, Telegram, Apple Podcasts, Vimeo, Mixlr, Zeno.fm, Rumble, Dailymotion, Patreon,
  Linktree and similar) or a known independent outlet, a mark covers nothing. A name typed in the editor never makes a
  website the movement's. The same rule decides which of the story's sources are shown unlinked, which public copies
  the editor form accepts and which the page shows.
* **What readers are told.** "on its own website" (for a statement) and "on a website run by a movement" (for any
  other source) appear only for a website on the known list, or one staff answered "Yes" for (the exact website name of
  that source), never on a shared website or a known independent outlet. The newsroom's mark and marks on older records
  keep the source and its website unlinked but never make that claim: an outlet named "IPOB" on a ministry's, the
  army's or the UN's website does not show that the movement runs it. Other parts of a "Yes" website, and a source
  unlinked only because its publisher names a movement, get the plain "(not linked)" with no claim. Unlinking more is
  safe; telling readers something false is not.
* **Why it is not linked.** The line "we do not link to the websites or statements of separatist and autonomist
  movements" appears only for a movement's statement and for a source on a known or "Yes" website (the same cases in which
  readers are told a movement is behind it). Any other unlinked source, such as a ministry's or the UN's page kept
  unlinked by the newsroom's mark or an older record, says "we keep it unlinked as a precaution".
* **Marking a website later.** Titles, publishers and "Carried by" names are checked for a movement's address when the
  source is saved. When a website is then marked as a movement's ("Yes" on the form, or the mark button), the story's
  other sources are checked again: before the story is public the mark is refused, naming the sources to remove and add
  again without the address. Once it is public its sources stay and refusing would keep the movement's website a link,
  so the mark is set and the page leaves out that text ("Title withheld", no publisher). The page checks this text again
  every time it is drawn, so a website added to the known list later is covered too.
* **Corrections and other text readers see.** A correction note (from the editor's form or from the newsroom) may not
  name a movement's website, nor the page of a source readers see unlinked, written with or without "https://",
  "www.", a port or a trailing dot ("facebook.com/ipob/posts/1"; for a page known only by its query,
  "vanguardngr.com/?p=48211"). Naming the website itself of an independent outlet or a shared website
  (vanguardngr.com, facebook.com) is still fine. Notes saved before a website was marked are checked again whenever they
  are shown (the story page, both previews and the corrections page), as is the story's free-text sources line: the address is replaced by "[address not shown]",
  and if it was written in a way that cannot be cut out cleanly ("ipob dot org"), the whole note is replaced by a line
  saying it is not shown. The newsroom's list of stories without a picture applies the same check to source titles and
  publishers. One page is one page however it is written: "m.facebook.com/ipob/posts/2", "facebook.com/...",
  "www.", "web." and "mbasic." forms, "/x/../" in the path, a port or "%2F". A page picked by its query
  ("youtube.com/watch?v=..."; "facebook.com/permalink.php?story_fbid=...") is that page only, picked by the parameter
  that names it (not the playlist), never every link to the script; tracking parts ("utm_...", "fbclid", "si") are
  ignored. Only a path made of platform words alone ("/watch", "/watch/live", "/permalink.php") is read with its query;
  on a shared platform such a path with nothing that picks a page ("facebook.com/watch/?ref=saved") is no one's page,
  while on any other website ("channelstv.com/live/") it keeps its path; a script with any other name keeps its path, and an account's own page ("facebook.com/ipob/videos") is always its path. Mobile forms
  ("m.", "mobile.", "web.") are read as the website itself on every website but a blogging platform's, where two blogs
  stay two websites, even one called "mobile". The other spellings a platform gives one page are the same page: a
  YouTube video at watch?v=, youtu.be/, /shorts/, /embed/ and /live/; a post on x.com or twitter.com under any account
  name or /i/status/; fb.com as facebook.com, and one Facebook post at permalink.php, story.php or /page/posts/ID, one
  video at /page/videos/ID, /watch/?v=, /watch/live/?v= or /video.php?v=, one profile at profile.php?id=N or /N; a
  Telegram post at t.me/s/... or telegram.me; an Instagram post at instagr.am, /p/, /reel/ or /user/p/; a TikTok video
  by its number; Facebook photos, group posts and reels, twitter.com/statuses/, TikTok embeds and YouTube attribution
  links too. One rule reads an address on every surface (text, a link, a second source, a public copy, a profile link and
  its name, the newsroom's check): defanged, full-width and spaced dots and backslashes are read (`ReaderText::deobfuscate`,
  sharing `MovementChecks::readableText`), every host by its one name (`canonicalText`), and the address is looked up by
  every written form of its page and every page it is under (`pageIn`, `pageOfUrl`, `withPrefixes`): a post under an
  unlinked account is that account's. The address kept unlinked is written the same way ("t.me/s/ipobchannel" is also
  "t.me/ipobchannel"). Accepted over-block: page forms are compared in lower case, so two YouTube videos whose ids
  differ only in case count as one page (it only ever unlinks more). Which pages are kept unlinked is one set for a
  story (`ArticleSource::shownUnlinkedPagesIn`), used by the story page, text and links, new sources, public copies and
  the site list: the sources unlinked for what they are, then every source at or under one of their pages, and so on
  until none is added (a report at an unlinked account's post keeps that post's other spellings unlinked). An address is
  read as every address it can lead to (`ReaderText::addressesOf`), on both sides: the sources kept unlinked and the
  address checked against them. That is the address and every address it carries, followed until nothing new turns up
  (at most 16; an address that carries more is never linked): a Google, Facebook or YouTube redirect, nested any number
  of times, is the page it leads to; an archive or cache copy (web.archive.org, archive.ph and its other names, an AMP
  cache, Google's cache) is the page it is of, query included ("web.archive.org/web/2024/https://www.youtube.com/watch?v=ID"
  is that video). So a movement's statement given as a redirect or an archive copy keeps the page it leads to unlinked.
  Each address is read as a browser reads it: the host percent-decoded ("%66acebook.com"), punycode read as its letters,
  in lower case, and "twitter.com/#!/ipobusa" read as "twitter.com/ipobusa". A short link that only leads into one
  platform (fb.watch, fb.me, fb.gg, vm.tiktok.com) counts as a page kept unlinked on that platform; a shortener or link
  wrapper that may lead to any website (bit.ly, linktr.ee, lnkd.in, t.co, l.facebook.com) is allowed as a link, as before
  this pull request (it is still refused as a public copy). A wrapper kept unlinked (a redirect such as "google.com/url"
  or "youtube.com/redirect", a link wrapper such as l.facebook.com, an archive or cache copy) keeps only what it carries
  unlinked, never its own page, so other redirects of the story and the pages they lead to stay linked. A search, hashtag
  or similar page with no account keeps its query ("x.com/search?q=%23EndSARS" is not "x.com/search?q=%23FreeNnamdiKanu").
  The site list for profile links is worked out by the scheduler every minute (`newsroom:warm-unlinked-pages`), so after
  a release with new rules no reader waits for it. Accepted over-block: any address carried in a source kept
  unlinked is kept unlinked too, even a tracking parameter's ("?ref=..."). Text is read with spaced and look-alike
  slashes joined, look-alike letters of other alphabets and small capitals read as Latin, and middle dots and other
  dot-like signs read as dots (`MovementChecks::readableText`). A page ends before a dot followed by a letter ("facebook.com/ipob.usa" is another page),
  but not before a full stop. "ipob . org", "ipob .org" and "ipob. org" are read as addresses; "IPOB. Org..." (a full
  stop before a capital) is not.
* **Fact checks and live updates (follow-up review of PR 62).** A fact check's claim, "who made the claim", explanation
  and "where the claim was made" link, and a live update's headline and text, follow the same rules: the form refuses
  a movement's address or the page of a source shown unlinked, and for the link also an address carried in its path,
  query or name. Saved before: the text is cut where it is shown, the claim link is shown as "the page where the
  claim was made is not linked" and left out of the page's ClaimReview data, and a link inside a live update is shown
  as plain text. A live update's text is also checked as readers see it once its Markdown is drawn ("ipob`.`org",
  "*ipob*.org"), and an older update that names such an address is withheld in full (cutting Markdown can break its
  links). The page's LiveBlogPosting data carries the same; its ClaimReview data is left out when the claim is
  withheld, and leaves out the claim's author when only that is withheld.
* **A public copy that is another unlinked page.** A movement statement's public copy may not be the page of another
  source the story shows unlinked: the form and the newsroom's check refuse it, and one stored before is not linked.
* **Staff profile links.** A profile belongs to no one story, so its links are checked against the whole site: the
  known list, every website marked as a movement's on any story, and the pages any story shows unlinked
  (`ProfileLinks`, reading the link and its name by the rule text uses against `SiteUnlinkedPages`: one list for the
  site that counts a source by `ArticleSource::unlinkedOnItsOwn` itself, kept under one cache key with its state (the
  sources' count, last id and last change, a count of saved or deleted sources, the movement list) and `RULES_VERSION`;
  after a change only the stories whose sources changed are worked out again, under a lock). A link that names one is refused when saved, and so is a name that names
  one (the error is then on the name); either is left off the author page and its sameAs data when shown. Bylines link
  only to the author page.
* **A link to a page shown unlinked.** A second source (a media report, say) may not be given the address of a page
  another source of the story keeps unlinked: the form refuses it, and one stored before is shown unlinked, with the
  neutral line.
* **Addresses inside a link.** A source's own address may not carry a movement's website in its path, query or name
  ("https://punchng.com/live?via=ipob.org"), nor before an "@" ("https://ipob.org@punchng.com/"): the form refuses
  it, and an address the server cannot read is checked as plain text. One saved before the website was marked is shown
  unlinked, with the neutral "kept unlinked as a precaution" line.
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
  migration `2026_12_14_000100_article_sources_movement_mark_by`, rollback drops the column). The newsroom's agent list of stories without a picture (`GET /stories/uncovered`) leaves out the address of every
  source readers see unlinked (`isShownUnlinked`). Rule marks:
  `ArticleSource::markedByRule`; when the form asks: `ArticleSource::needsMovementSiteAnswer`; wording:
  `ArticleSource::claimHostsIn`; outlets a staff mark is refused on: `App\Services\Newsroom\IndependentOutlets`.
  `movement_mark_by` is not mass assignable; the controller sets it with `forceFill`. Which note readers get:
  `ArticleSource::unlinkedForMovement`. Text checked again when shown: `ArticleSource::readerText` against
  `ArticleSource::readerAddresses` (the known list plus `movementDomainsIn`). A mark that adds a website re-checks the
  story's other sources: `ArticleExtrasController::textsNamingNewMovementSite` (via `ArticleSource::textsNaming`). The
  newsroom's correction-note check (`NewsroomController::refuseMovementAddress`) uses the same websites
  (`readerAddresses(movementDomainsIn(...))`), so a mark on an independent outlet or a shared website is ignored there.
* One check for every text readers see (round 8 of PR 62): `App\Services\Newsroom\ReaderText`. `ReaderText::forSources`
  builds the terms for a story: the addresses (`ArticleSource::readerAddresses`) and the host and path of each source
  shown unlinked. `named()` finds them (also percent-decoded), `shown()` is for short text, `note()` cuts a correction
  note, and `terms()` feeds `ArticleSource::readerText` and `unlinkedOrigin`. Used in `article.blade.php` (sources,
  the free-text sources line, corrections, the retraction banner; so both previews), `pages/corrections.blade.php`,
  `NewsroomController::refuseMovementAddress` and `sourcesForAgents`, and `ArticleExtrasController::storeCorrection` and
  `addSource`. Follow-up review of PR 62: `pagesOf()` (public, kept per address) also drops mobile and alternate labels ("m.",
  "web.", "www.", which is how it reaches the registrable domain), resolves "..", and writes a query-picked page with its
  one page parameter (`pageForm()` splits a text's queries so their order does not matter; a page term may not be
  followed by "_"); `mayLink()` decides whether an address may be a link (fact check claim link, `unlinkHtml()` for live
  updates); `label()`/`isPage()` name a term to staff; `ofTerms()` lets `ArticleSource::readerText` use `shown()`.
  Used also by `ArticleExtrasController::saveFactCheck` and `storeLiveUpdate`, the fact check and live update parts of
  `article.blade.php`, and `SchemaBuilder::article`. `ArticleSource::isShownUnlinked` also unlinks a source whose page
  is the page of a sibling shown unlinked on its own (`unlinkedOnItsOwn`). The spaced-dot forms are read in
  `MovementChecks::namedAddress`. An address inside a source's own address: `PublicCopy::namedInAddress` (shared with `PublicCopy::problem`),
  used by `ArticleSource::addressNamesMovementSite` (part of `isShownUnlinked`), by `textsNaming` (label "address") and
  by the source form.
* Tests: `tests/Feature/SearchVisibilityTest.php`, `tests/Feature/TraceableSourcesTest.php`, four new tests in
  `tests/Feature/Newsroom/MovementsDeskTest.php`, one in `tests/Feature/PodcastTest.php`, checks in `StoryCoverTest`, and updated expectations in `SearchSignalsTest`,
  `DisclosureAndSourcesTest` and `MovementsDeskTest`; follow-up review: `tests/Feature/ReaderTextFollowUpTest.php` (57).
