# Coverage hubs and the accountability tracker

Audit brief of 13 December 2026, items 11 and 12. Branch `claude/audit-p2-desks-1bc1de`. Not deployed.

## What readers get

### Three permanent hub pages

| Page | Address | Kept by |
|---|---|---|
| Imo and the South East: promises versus delivery | `/hubs/imo-south-east-promises` | Accountability and South-East desk |
| Igbo culture and the diaspora | `/hubs/igbo-culture-diaspora` | Igbo News desk |
| Nigeria elections and public services, explained | `/hubs/nigeria-elections-explained` | Politics desk |

Each hub page has:

- **A short introduction in plain words.** It says what the page covers and how we check things. It states no facts about events, so it cannot go out of date.
- **The desk that keeps it.** These are newsroom desks, not invented people.
- **Key stories.** Our newest explainers, analysis and fact checks on the subject.
- **Latest reporting.** Our newest other stories on the subject.
- **Links to the sections and tools behind the page.**

The story lists update themselves when stories are published. Nobody has to pick stories by hand. Only published stories appear. Drafts, scheduled stories and embargoed stories never do.

The South East page also shows the **project tracker** for Imo, Abia, Anambra, Ebonyi and Enugu. The elections page also shows **verified election records** from the political database.

**When a hub has nothing yet,** it says "Coverage is coming" rather than showing filler. It is also kept out of Google until it has at least three stories or a verified record. The sitemap follows the same rule.

**Links into the hubs:**

- A story that belongs to a hub shows "Part of our coverage: …" with a link to the hub.
- The matching section pages show an "In focus" link to the hub.
- The Accountability page links to the South East hub.

### How the hubs choose stories

The rules are in `config/hubs.php` and can be changed there.

- **South East hub:**
  - stories in Accountability, Governance, Public policy, Investigations, Fact check or Nigerian politics that carry the topic South-East, Imo, Abia, Anambra, Ebonyi or Enugu;
  - analysis, explainers and fact checks in the South-East section;
  - any story that an editor has linked to a verified South East tracker record.
- **Igbo culture hub:**
  - stories in Culture & festivals, Heritage & history or Diaspora;
  - stories from other sections that carry one of those three topics.
- **Elections hub:**
  - stories in the Elections section;
  - explainers in Nigerian politics, Governance, Public policy or Fact check.

### The project tracker (Accountability › Public project tracker)

The tracker already existed (records, newsroom screens, checking by a second person, audit log). This branch adds what the brief asked for:

- **The promise.** What was promised, quoted from the source, and a link to where it was said. The newsroom form will not save a promise without its link.
- **Amounts only when verified.** A money figure can only be saved together with the document that states it. Readers see the figure only when that document is recorded; otherwise the page says "Not verified". Older records that have amounts but no such document now show "Not verified" too.
- **A clearer table.** Its columns are: project, responsible office, promise, amount, status, latest documented update and source. It has a caption and row headers for screen readers, and it scrolls sideways on phones.
- **The project page** now shows "What was promised", "Money", the latest documented update and the record's permanent reference address. The address never changes once the record is published; this was already true and is unchanged.
- **When the tracker has no records,** it says "The first verified records are being added" and is kept out of Google until it has records.

Editing uses the existing newsroom screens and permissions. `politics.manage` lets editors add and edit records. `politics.verify` lets editors and fact checkers verify them. Every change is written to the audit log. No new permission was needed. Changes in these screens now refresh the public page cache straight away.

## Why the tracker ships empty

The brief says to add an Imo project only if it can be checked against an official document we actually opened. We found official documents (listed below). But on this site a tracker record becomes public only after **a named member of staff verifies it in the newsroom screens**. A record put in by code would skip that check, so we did not add one. An editor can enter the first record in a few minutes from the sources below. A second person then verifies and publishes it.

## Candidate Imo projects for the first records

**Main source:** Imo State Government, *Budget Implementation Report, Quarter Three 2026*, published 27 October 2026.

- It is linked from the state's own page: https://imostate.gov.ng/Content/SFTAS/SFTAS_1?ID=2026_12
- The PDF itself is stored on another company's file storage, not on the gov.ng site: https://axxpoint-bucket.s3.us-west-2.amazonaws.com/pdf/IMSG_2026_Q3_Budget_Report.pdf

The projects are in Table 20, "Capital Expenditure by Project". The figures there are the 2026 budget for each project and the money the state reports spending on it. **They are not contract sums, and they say nothing about how much work has been done on the ground.**

**What was checked, and by whom:**

- A research helper opened these sources on 13 December 2026.
- I downloaded the report myself and confirmed rows 1 and 2 and the publication date.
- I did not check rows 3 to 6 myself. An editor must check every row against the document before entering it.

| # | Project (as written in the source) | Responsible office (as written) | What the source shows |
|---|---|---|---|
| 1 | CONSTRUCTION OF OWERRI-OKPALA-OWERRINTA ROAD | Ministry Of Works & Infrastrutural [sic] | 2026 budget ₦120,000,000,000.00; spent January–September ₦75,622,127,201.25 (63.0%). It is also listed as a major investment in the 2026 Citizens Budget, p.15. **Not documented:** contractor, contract sum, completion date, progress on the ground. |
| 2 | RECONSTRUCTION/REHABILITATION OF OWERRI-ELELE ROAD | same ministry | 2026 budget ₦223,987,000,000.00; spent January–September ₦68,095,720,090.42 (30.4%). A newspaper reports a contract with Craneburg on a federal road; we have not seen the official award document. |
| 3 | REHABILITATION AND COMPLETION OF OVERLAY OF OWERRI-MGBIDI-ONITSHA (name cut off in the table) | same ministry | 2026 budget ₦54,987,000,000.00; spent January–September ₦11,314,566,070.00 (20.6%). |
| 4 | CONSTRUCTION OF ASSUMPTA- UMUGUMA-HOSPITAL-CHOSEN DREAMLAND HOTEL (road) | same ministry | 2026 budget ₦8,870,708,076.25; spent January–September ₦1,637,000,000.00 (18.5%). |
| 5 | ESTABLISHMENT OF STATE WATER PROJECTS ACROSS THE STATE | Office Of The Executive Governor | 2026 budget ₦65,415,000,000.00; spent January–September ₦12,416,506,256.53 (19.0%). This covers many schemes; the source does not name the places. |
| 6 | Ehime–Nguru–Aba Branch–Mpam–Umuokirika–Ekwereazu road (21 km, Imo–Abia–Rivers) | Niger Delta Development Commission | Federal Ministry of Information report, 17 February 2026: https://fmino.gov.ng/nddc-assures-timely-completion-of-21-km-imo-abia-rivers-road/ It says work is ongoing and phase two would "soon be awarded". **No amount or completion date given.** |

**How to enter row 1 (suggested):**

- **Sector:** roads. **State:** Imo. **Status:** Work ongoing, or "Status unclear" until a reporter confirms what is happening on the ground.
- **Responsible office:** Imo State Ministry of Works.
- **Budget:** ₦120,000,000,000. **Spent:** ₦75,622,127,201.
- **Document for these amounts:** the Q3 report link above.
- **Official source:** the imostate.gov.ng page above.
- Leave the promise empty until we have the words of an actual promise and a link to where it was made.
- Add a dated update: "27 Oct 2026: Q3 budget report shows ₦75.6bn spent of ₦120bn budgeted", with the report as its source.
- Then ask a second person to verify the record and publish it.

**Sources we could not use:**

- Federal 2025 and 2026 budget detail PDFs: too large to open.
- Imo "Track a Project" and "Awarded Contracts" pages: page not found.
- The Federal Ministry of Works page: it showed no content.
- The 2026 Citizens Budget tables: they are pictures, so their figures could not be read.

## Owner decisions

1. **Whether to enter the first tracker record** from the list above, and which one. This is editorial work for a named verifier. No code change is needed.
2. **The hub addresses** (`/hubs/...`). Changing them after release would need redirects.
3. **The desk names** shown on the hubs. They are in `config/hubs.php`.

## Undoing it

- **Code:** revert the merge commit.
- **Database:** one migration, `2026_12_13_000400_tracker_promise_and_amount_source`. It only adds three empty columns to `public_projects`. `php artisan migrate:rollback --step=1` removes them. No existing data changes either way.
