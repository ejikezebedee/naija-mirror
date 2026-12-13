# Hub drafts: explainers and tracker records waiting for editorial review

Prepared 13 December 2026 for the three hubs (`docs/newsroom/HUBS-AND-TRACKER.md`). **Nothing here is published or in any
database.** Every draft is marked `"review_status": "pending"`. An editor must check each fact against its source before
anything is loaded, and loading still only creates an unpublished draft.

## What is here

| Hub | Drafts | Section |
|---|---|---|
| Nigeria elections and public services, explained | `nigeria-elections-explained/2027-election-dates-and-deadlines.md`, `check-your-voter-card-before-2027.md`, `how-voting-works-at-your-polling-unit.md` | Elections (Politics) |
| Imo and the South East: promises versus delivery | `imo-south-east-promises/imo-2026-budget-in-numbers.md`, `imo-q3-2026-budget-report-explained.md`, `how-to-read-an-imo-budget-report.md` | South-East, topic South-East |
| Igbo culture and the diaspora | `igbo-culture-diaspora/igbo-ukwu-what-was-found-and-how-old.md`, `ogbunike-and-arochukwu-unesco-tentative-list.md` | Heritage & history, topic Heritage |
| Imo tracker | `tracker-candidates.json`: 8 project records ready for review, 3 listed as not ready | Accountability tracker |

All sources were opened on 13 December 2026. Each draft lists its sources (link, publisher, date opened) and an
`unverified` list: things the documents do not settle, which must not be added to the text without a new source.

## The draft format

A markdown file that starts with a JSON block between two `---` lines, then the story body:

```
---
{
  "draft_id": "hub-how-voting-works-at-your-polling-unit",
  "hub": "nigeria-elections-explained",
  "section": "elections",
  "topics": [],
  "kind": "explainer",
  "title": "…",
  "deck": "…",
  "as_of": "2026-12-13",
  "review_status": "pending",
  "approved_by": null,
  "approved_on": null,
  "sources": [{ "title": "…", "url": "https://…", "publisher": "…", "type": "official", "accessed_on": "2026-12-13", "published_on": null }],
  "unverified": ["…"]
}
---
Body in the newsroom's markdown. No tables (the site does not show them); use lists.
```

- `draft_id` is the draft's permanent identity. Never change it, and never reuse it for another draft: the loader uses
  it (with a hash of the file) to make sure a draft is loaded only once, wherever the file is when it is loaded.
- `section` and `topics` are slugs that already exist on the site. They decide which hub the story appears on. All
  three sections used here come from migrations (Elections from `2026_12_13_001100_elections_section`).
- `kind` is `explainer`, `analysis` or `news`.
- Source `type` is one of the newsroom's source types (`official`, `document`, `data`, `interview`, `media`, `other`).
- The byline is the staff member who loads the draft (`--author`, required). Drafts are never loaded under the
  automated newsroom's system account, because these are staff-reviewed explainers. Reader-facing text never says the
  story was written by AI; the loader refuses a draft that does.

## How a draft goes live

1. **Review.** An editor reads the draft next to every source, corrects anything that does not match, and removes
   anything the source does not support.
2. **Approve.** In the file, set `"review_status": "approved"`, `"approved_by": "<editor's name>"` and
   `"approved_on": "YYYY-MM-DD"` (a real date, not in the future). (For a tracker record, the same three fields are on the record in
   `tracker-candidates.json`.)
3. **Check without writing:**
   `php artisan hub-drafts:import article docs/newsroom/hub-drafts/<hub>/<file>.md --dry-run`
4. **Load as a draft story:**
   `php artisan hub-drafts:import article docs/newsroom/hub-drafts/<hub>/<file>.md --author=<user id>`
   (an active staff member who may create stories; they become the byline). The story is created through the normal newsroom write path as a **DRAFT**, with its sources attached. It does
   not appear on the site or on the hub.
5. **Publish by the usual path** in the newsroom screens: review, approval, publish. The loader cannot publish.

For a tracker record:

- check: `php artisan hub-drafts:import tracker <record id> --dry-run`
- load: `php artisan hub-drafts:import tracker <record id> --author=<user id>`

The person loading it must be allowed to manage the tracker (editors). The record is created **unpublished and
unverified**. A different staff member must verify it before it can be published, as for any record typed into the
newsroom form.

The loader refuses (and writes nothing) when a draft is not approved, has any problem (unknown hub, section or topic,
missing or bad source, a table, raw HTML, an unsafe link, placeholder text, AI wording, too short or too long), or was
already loaded. "Already loaded" is decided by the draft's `draft_id` (or the tracker record's `id`) and a hash of its
content, kept in the audit log as event `hub_draft.loaded`, not by the title or the file's location, so retitling a
story in the newsroom, or copying the file somewhere else, does not allow a second copy. The content hash covers what
readers would get (title, deck, body and sources), so the same story under a new `draft_id` is refused too. Two loads of the same draft at
the same moment are serialised by a lock.

## Loading on the live site

The production image does not contain the `docs/` folder (`.dockerignore` leaves it out), so the commands above, and
the default tracker file, work only in a development checkout. On the live server, copy the approved file into the app
container, load it, and delete the copy. We chose this over shipping the drafts inside the image, so that unreviewed
drafts never sit on the production server.

The app containers (as in `docs/HANDOVER.md`): production `app-hrqivekvguedt1qcbt9ykqey`, staging
`app-drtqdwmqqdam7nuregtbkpny`. Try a load on staging first: run the same steps with the staging name in place of
`app-<id>`. Staging has its own database, so the load must then be repeated on production.

1. Approve the draft in the repository (step 2 above) and use that approved file.
2. Copy it to the server: `scp <file>.md kvm4:/tmp/hub-draft.md`
3. Copy it into the container: `ssh kvm4 "docker cp /tmp/hub-draft.md app-<id>:/tmp/hub-draft.md"`
4. Check it: `ssh kvm4 "docker exec app-<id> php artisan hub-drafts:import article /tmp/hub-draft.md --dry-run"`
5. Load it: `ssh kvm4 "docker exec app-<id> php artisan hub-drafts:import article /tmp/hub-draft.md --author=<user id>"`
6. Delete the container copy: `ssh kvm4 "docker exec -u root app-<id> rm -f /tmp/hub-draft.md"`
7. Delete the server copy (always, even if step 6 failed): `ssh kvm4 "rm -f /tmp/hub-draft.md"`

For a tracker record, use `tracker-candidates.json` in the same way:

1. `scp docs/newsroom/hub-drafts/tracker-candidates.json kvm4:/tmp/tracker-candidates.json`
2. `ssh kvm4 "docker cp /tmp/tracker-candidates.json app-<id>:/tmp/tracker-candidates.json"`
3. Check: `ssh kvm4 "docker exec app-<id> php artisan hub-drafts:import tracker <record id> --file=/tmp/tracker-candidates.json --dry-run"`
4. Load: `ssh kvm4 "docker exec app-<id> php artisan hub-drafts:import tracker <record id> --file=/tmp/tracker-candidates.json --author=<user id>"`
5. Delete the container copy: `ssh kvm4 "docker exec -u root app-<id> rm -f /tmp/tracker-candidates.json"`
6. Delete the server copy (always): `ssh kvm4 "rm -f /tmp/tracker-candidates.json"`

Loading writes to the production database (an unpublished draft only), so it needs the owner's go-ahead like any other
production change.

## What each hub has, and what is still missing for "substantial content"

A hub is shown to Google only once it has at least three published stories or a verified record.

**Elections hub: three explainers.** Enough to reach three stories once they are reviewed and published. Missing:

- INEC's full timetable and schedule of activities for 2027: INEC refers to it, but we could not find it on its site
  (only the dates in its press releases were used);
- confirmation of the 28 governorship states: the draft names them from INEC's updated final list of governorship
  candidates, which has a list for each of those states; the calendar itself does not name them;
- the text of the Electoral Act and INEC's 2026 regulations and guidelines (the regulations PDF is about 18 MB and was
  not opened);
- anything on public services (national identity number, passports): no primary documents were gathered.

**Imo hub: three explainers and eight tracker records.** One verified tracker record, or the three explainers once
published, would make the hub visible. Missing:

- the 2026 Imo Appropriation Law and the 2025 fourth-quarter budget report are scanned images on the state website,
  so their numbers could not be read or used;
- the Citizens Budget's tables are images; only its text was used;
- the text of the governor's 2026 budget speech (only press reports were found; they were not used);
- an official promise for the Owerri–Elele road and the Owerri–Mgbidi–Onitsha overlay (in `not_ready`);
- no reporter has checked any project on the ground, so every record says "Status unclear";
- Abia, Anambra, Ebonyi and Enugu: no documents were gathered.

**Igbo culture hub: two explainers.** One more published story is needed. Missing:

- a diaspora piece: the federal Nigerians in Diaspora Commission website currently carries injected spam pages, so
  it was not used as a source;
- a culture or festival piece backed by a primary document;
- the National Language Policy: no official copy was found, and it was reportedly changed later.

## Documents that could not be reached or used

- Cardiff University's open-access copy of the 2022 Igbo-Ukwu paper (African Archaeological Review): the site showed a bot check, which we did not
  try to get past. The same paper's open copy on PubMed Central was used instead.
- Imo State 2026 Appropriation Law and 2025 Q4 budget report: scanned images, no readable text.
- Imo State "Track a project" and "Awarded contracts" pages: not found on the state website (from the earlier
  hand-over notes).
- Federal budget documents: too large to open for this work (from the earlier hand-over notes).
- nidcom.gov.ng: compromised with spam pages; not used.
- The Federal Ministry of Information page on the NDDC Ehime–Nguru road was not re-opened (listed in `not_ready`).
