# Global coverage: decisions for the owner

Written 11 December 2026 for the owner, in plain English. Nothing in this document has been published, and nothing
on the branch `feature/global-coverage` is live. This is not legal advice: it is what we found in published sources,
so that you and, ideally, a Nigerian media lawyer can decide.

## The movements desk: your decisions of 12 December 2026 (branch `feature/movements-desk`)

This section records what you decided on 12 December 2026 and how it is built. Where it differs from the older text
further down (Decision 1, Decision 2 and "How the guardrails work"), this section applies. Nothing here is deployed.

### What you asked for
The Autonomist Movements section should carry **the movements' own news and statements that mainstream media will not
carry**, not descriptive write-ups. The movements desk is separate from the general country coverage.

### Your decisions, in your words
1. **Banned or proscribed groups (for example IPOB): "Report them, attributed".** As passed on to us: their statements
   are published as clearly labelled claims ("IPOB said in a statement ..."), with independent facts where available,
   and their websites are **never linked**.
2. **"Automatic"**: movement stories that pass every check of the site are published on their own, without a person's
   approval.
3. **The public page (MV-9)**: "All this unnessery think that you published here already must be remove only news
   should be here: https://thenaijamirror.com/autonomist-movements".
4. **No censorship (MV-10, 12 December 2026)**, your words exactly: "continue what your doing, but i dont want to sensor
   or blacklisted and movement's news let the world read there news that what i want". As built: any movement's news
   is published, whether or not it is on our list; no topic is off-limits (accusations against governments,
   declarations of independence, sit-at-home or shutdown orders, arrests of their members, their own casualty figures),
   always reported as the movement's claim; a story is never refused because its subject is sensitive or its claim is
   unconfirmed (the "could not independently confirm" line covers that); the movement daily limit starts at 15 and you
   can change it. Two content limits stay: we never reproduce a direct call to kill or attack people, and never print
   donation, payment or recruitment details (accounts, links, phone numbers); we may report that a group called for
   something. Their websites stay unlinked, as you decided before: readers read the full story on our site.

### The legal risk you accepted
The risk under Nigeria's **Terrorism (Prevention and Prohibition) Act 2022** was explained to you and you accepted it
(see "Legal risks" below: section 13 counts spreading "terrorist information" and giving "information or moral
assistance" as support for a terrorist group, at least 20 years in prison, and **we found no exemption for
journalism**). Publishing a proscribed group's statements, even attributed and unlinked, is closer to that line than
reporting about the group. The guardrails below reduce the risk; they do not remove it. MV-10 widens what is published
(shutdown orders, declarations of independence and unconfirmed claims of any movement, reported as their claims), which
moves the desk closer to that line again; only a direct call to kill or attack people and donation, payment or
recruitment details are left out. This is still not legal advice, and our recommendation that a Nigerian media lawyer
reads this document before the switch is turned on stands.

### What is built
* **The switch is now on your newsroom screen** (Admin, Newsroom desk: "Switch the movements desk on"), saved in the
  database and written to the audit log like the desk's own switch. Only the owner and administrators can change it.
  The old server setting `NEWSROOM_MOVEMENTS_DESK` is now only the starting value until the switch is first saved.
  Off means what it meant before: every movement story is refused, in every section.
* **A separate daily limit for movement stories** on the same screen ("Movement stories per day", 15 to start since
  MV-10, 0 for no separate limit), inside the desk's own daily limit. It keeps general news in each run; it is not a
  limit on the movements' news. With 0, movement stories and general stories simply take turns in the run's order.
* **No human approval by default**: movement stories that pass every check are published automatically. The setting
  `NEWSROOM_MOVEMENT_HUMAN_REVIEW=true` on the server puts them back in Review for a person.
* **A movement's own statement can be a source** of a movement story, while the switch is on. The server opens it and
  checks the quoted words, title and outlet on it like any other source. Readers never get a link to it: the story's
  source list shows "Statement by IPOB (not linked)" and its date. Its address is kept on the server only and appears
  nowhere in the page, the news feed, the structured data, the sitemaps or the public API. Since 2026-12-13 the line
  also says where it was published ("on its own website", or "as carried by <outlet>" for an independent outlet's
  reprint), gives the title and a one-line reason why it is not linked, and, when the newsroom or your staff give one
  that checks out, a link to a public copy on another website (an official, court, UN or independent outlet's page with
  the same words; never a movement's website). See `docs/editorial/SEARCH-VISIBILITY-AND-SOURCES.md`.
* **The public page shows only news (MV-9)**: `/autonomist-movements` now shows the title, the published movement
  stories (newest first, in pages) and, once there are stories, a plain filter by country. The list of 116 movements
  with descriptions, the introduction, the "How we cover these movements" box and the Wikipedia credit are gone. With
  no stories it says "No stories yet." The country pages (`/autonomist-movements/nigeria` and so on) show only their
  stories too. The list stays in `config/autonomist_movements.php`, where the server uses it for its rules. The sitemap
  lists the page only once it has a story; country pages still need 3 stories. The page addresses did not change, so
  nothing needed a redirect.
* **The automated newsroom has a movements desk step** in each daily run when the switch is on: it looks for fresh
  statements and news (72 hours at most) from the movements, prefers items mainstream media has not carried, rotates
  across movements and countries, and writes attributed reports that its verifier checks.

### What the server enforces (the newsroom cannot turn these off)
* Switch off: every movement story refused, in every section (unchanged).
* A movement's own page is a source only in a movement story, only while the switch is on, and only marked as a
  movement's statement naming the movement. Since MV-10 that may be **any** separatist or autonomist movement, on our
  list or not; only a state body ("Nigerian Army", "Government of Cameroon", a police force) is refused, because its
  statement is an ordinary source. In every other story websites run by a movement are still refused.
* **One statement can be enough** (your intent, "Report them, attributed", added after the first review on 12
  December): a movement story may rest on a single movement statement when its text says "The Naija Mirror could not
  independently confirm ...", every claim taken from the statement is marked as the movement's claim, and the headline
  attributes it. Any other claim in the story still needs two independent websites.
* **Which website counts as the movement's.** When the statement sits on the movement's own website (a site on the
  server's list, or one whose own name, as its page shows it, is the movement or names a movement, such as "Biafra
  Herald"), every other page of that website in the same story is the movement's too: it must also be marked as a
  statement, never counts as independent and is never linked, and that address may not be written anywhere readers
  see. When an independent outlet republished the statement (its name is "Vanguard", a press-release service), that
  outlet's other reports stay ordinary sources and may be linked. Since the second review, a website whose own name
  names a movement ("Radio Biafra") is the movement's in every case, even without a statement from it in the story:
  the newsroom must mark its pages as statements or cite an independent website. Names match as whole words only
  ("Amendment Watch" or "Golf Digest" are not caught). This rests on the website's name, so a movement website that
  calls itself something neutral is not recognised by the server; the verifier is told to check. A statement your staff
  add by hand counts as being on the movement's own website only when that website is on the server's list; otherwise
  it is treated as a reprint and the outlet's other reports stay linked.
* The statement is never a link: the server refuses a story whose text links to a movement's website, or writes the
  address of one it knows (subdomains such as news.ipob.org, escaped or encoded forms, other full stops such as
  "ipob。org", invisible characters or accents inside the name, "ipob[.]org" and "ipob dot org", and every source's
  title, outlet and movement name included), and shows the statement without its address. Correction notes the newsroom
  posts on a story are held to the same address rule.
* A claim resting on the statement alone must be marked as the movement's claim, its own words must say so ("IPOB
  said ..."), and every sentence of the headline, summary and text that repeats it must give it **to the movement**
  (the rule rewritten after the second review). The movement must be the one speaking, with a real attribution verb
  such as said, claimed, alleged, according to, reported ("urged", "warned" do not count):
  * accepted: "IPOB said ...", "The Indigenous People of Biafra (IPOB) said ...", "IPOB's spokesman, Emma Powerful,
    said ...", "A spokesman for IPOB said ...", "..., IPOB said.", "according to IPOB", and right after a sentence
    naming it "The group said ...", "The separatist group said ...", "The proscribed group claimed ...", "It said ...";
  * any name of the same movement counts: "IPOB" and "Indigenous People of Biafra", "MAK" and its full name, and
    "Biafran separatists", "Ambazonian separatists" (a list of other names in `config/autonomist_movements.php`; a
    movement not on it is matched by its own name);
  * refused: the claim in our own voice; the claim given to someone else ("..., police said, in a crackdown on IPOB");
    "it was reported"; a second clause ("Soldiers arrested 12 members, and IPOB says it will protest"); a critic or
    opponent presented as the movement ("anti-IPOB vigilantes said", "an IPOB critic said", "former IPOB members
    said").
  The headline attributes in its main clause ("IPOB says ...", "IPOB: ...", "According to IPOB, ..." or
  "..., IPOB says"), and the story names the movement. A quotation found only in the statement counts only as the
  movement's own words: its speaker must be the movement, or its name with a role such as spokesman or leader, never
  "IPOB critic" or "Not IPOB". When the claim's text carries details of how it was made ("in a statement signed by its
  spokesman ... on Monday"), only the claim itself is compared with the story's sentences. The movement's own language
  ("Biafra Republic", "occupation forces", "freedom fighters") is allowed when it is quoted or credited to it (MV-10).
  Every other claim still needs two independent websites that are not run by any movement. Quotation limits are
  unchanged.
* When every source is a movement's, or a movement's claim has no independent source, the text must say "The Naija
  Mirror could not independently confirm ...".
* No loaded or celebratory words in the desk's own voice (a list of about 30, such as "freedom fighters", "heroes",
  "martyrs", "terrorists", "bandits"); the neutrality checklist and no opinion pieces, as before.
* The separate daily limit for movement stories.

What these checks **cannot** do: they read words and sentence shapes, not meaning. A sentence that rewords the claim
completely is not caught; an unusual sentence shape can be refused although it is correct (the newsroom is told the
accepted forms) or, rarely, accepted although the speaker is someone else ("Police who arrested IPOB members said ..."
is refused, but not every such shape is foreseen). The loaded-words check only knows its list.
The server cannot judge whether a story is fair, whether it amplifies a call to violence in other words, or whether a
statement page really belongs to the movement it names.

### What only the newsroom's instructions cover (checked by its own verifier, not by the server)
Including an independent source and the government's side whenever one exists; the two content limits of MV-10
(never reproducing a direct call to kill or attack people, never printing donation, payment or recruitment details),
while shutdown ("sit-at-home") orders and other calls are reported as news, attributed; never refusing a story for its
subject or because its claim is unconfirmed; stating bans and designations; checking that a statement
is genuine and comes from the movement named; the photo rule (no flags, emblems, insignia, uniformed members or rally
material); preferring items mainstream media has not carried. These are in
`newsroom-plugin/skills/editorial-style/references/autonomist-movements.md`, `agents/movements-editor.md` and
`commands/movements.md`. With automatic publication no person reads a movement story before readers do.

### Movement websites the server knows
The server's list grew from 7 to 18 websites. Each new one is the website the English Wikipedia article on the group
shows for it (read on 12 December 2026); that each group still runs it was not checked further. Websites we saw but
did not add are listed as unconfirmed next to the list in `config/autonomist_movements.php`. A movement's page on any
other website must still be marked by the newsroom; the server cannot recognise it by itself.

## What you asked for, and what is built

1. **News from all 54 African countries, from their own local outlets.** Each country (and Western Sahara) now has its
   own page, for example `/countries/ghana`, and the Africa section has a "Filter by country or territory" list. The
   automated newsroom has a list of 214 local outlets for Africa and a daily rotation, so every country is looked at
   at least once a month, and Nigeria every day.
2. **An "Autonomist Movements" menu.** A new top-level menu item and page lists 116 movements in 46 groups (40 African
   countries, Western Sahara, and territories of France, Portugal, Spain, the United Kingdom and Yemen), each with a
   short neutral description written by us from the Wikipedia list you named. The page states plainly that inclusion
   is not endorsement and that the list needs checking. **The automated newsroom cannot publish any story about these
   movements, in this section or any other, until you switch it on** (see decision 1).
3. **Direct English news from Asia and the Americas.** New sections Asia and Americas (under World), with country
   pages and filters for your 53 Asian and 58 American entries, and 171 Asian and 155 American local outlets for the
   newsroom.

## Decisions only you can make

### Decision 1: Should the automated newsroom write about movements at all?
(Updated 12 December 2026: the switch is now on the newsroom screen, movement stories are published automatically and
a movement's own statement can be an unlinked source; see the movements desk section above.)
A switch on the server (`NEWSROOM_MOVEMENTS_DESK`) is **off**. Only the words true, 1, yes or on switch it on; anything
else, including "off" or a typo, leaves it off.

**While it is off**, the server refuses every movement story from the newsroom, in every section. It counts as a
movement story if it is filed in Autonomist Movements, if the newsroom marks it as one, or if its headline, summary,
text, claims or quotations name a separatist organisation, campaign or designated person on a list kept on the server
(for example IPOB, Biafra, Eastern Security Network, MASSOB, Nnamdi Kanu, Simon Ekpa, Ambazonia, MAK, Oromo
Liberation Army, Polisario, Azawad; 44 names in all, in `config/autonomist_movements.php`). This is strict on purpose:
it also stops the newsroom covering, for example, a court hearing in the Kanu case or a story that mentions the Biafran
war. Your own editors can still write those stories by hand. Ordinary news about a place (Tigray, Somaliland, Zanzibar)
is not caught unless it names one of those organisations.

**If you switch it on**, the server, for every movement story in any section:
* refuses it unless the newsroom has marked it as a movement story;
* refuses any claim that is not backed by two different websites, and any quotation that does not appear on two
  different websites;
* refuses it without the full neutrality checklist, and refuses opinion pieces;
* refuses, in every story, sources on websites run by a movement (a starting list of 7 sites, for example IPOB's and
  the Polisario Front's; more can be added);
* puts every accepted movement story in Review: **a person must approve it in the newsroom before it is published.**

What the server **cannot** check: whether "two different websites" are truly independent of each other beyond the
movement sites it knows, whether the text is fair, whether the other side's view is included, or whether something is
said in the body without being listed as a claim. Those rules are in the newsroom's instructions and are checked by
its own verifier, and then by the person who approves the story.

Our recommendation: keep it off until a lawyer has read this document. Then switch it on for a trial; every story will
wait for a person anyway.

### Decision 2: Should the movements page be public at all?
(Decided 12 December 2026, MV-9: the page shows only news; the list below is no longer shown.)
The page itself only lists movements and links to our reporting. Some of the groups behind these movements are banned
or designated terrorist organisations (below). We left organisation names out of the public page on purpose: the list
names organisations for some movements, including some lawful political parties whose link to a cause is not verified.
The one name of that kind on the page is the Sahrawi Arab Democratic Republic, because it is the name of the claimed
state itself (recognised by some countries and a member of the African Union); the page says so. You can decide to keep the page, to publish only the reporting without the list, or to remove the menu
item (a small change we can make for you).

### Decision 3: Wikipedia's own warning
The Wikipedia list you named carries a warning (since September 2026) that parts of it may have been written by a
machine and need checking. Our page says so. You may prefer that we check each entry against a second source before
the page goes live; that is a few days of research.

### Decision 4: Release
Nothing is deployed. The release needs your approval, like every release. It adds three sections (Asia, Americas,
Autonomist Movements) to the live database; nothing is deleted and the change can be undone.

One check before release: existing topics whose address matches a country (for example `/topics/nigeria`) will move
to the country page (`/countries/nigeria`) only if the topic's name is the country's name. A topic that only shares
the address (a person called Jordan, the US state of Georgia named "Georgia (US)") keeps its own page. A topic named
exactly like a country but meaning something else (the US state named just "Georgia") would move by mistake, so we
will list the live topics with country addresses and check them with you before releasing.

## Which listed groups are banned or designated as terrorist

"Opened" means we opened and read the source; "search result" means we only saw it in a search result. Where we write
"not found", that means we did not find it, not that it does not exist. Our search budget ran out before some checks
were done; those are marked.

### Nigeria
* **IPOB (Indigenous People of Biafra): proscribed as a terrorist organisation.** The Federal High Court in Abuja
  granted the order on 20 September 2017 on the Attorney-General's application, after a presidential proclamation. A
  State High Court in Enugu nullified it on 23 October 2023, but on 30 January 2025 the Court of Appeal in Abuja
  confirmed the proscription. IPOB appealed to the Supreme Court (reported 8 February 2025); we did not find the
  outcome. Its leader, Nnamdi Kanu, was convicted of terrorism and sentenced to life imprisonment on 20 November 2025;
  the judge held that his **broadcasts**, including "sit-at-home" orders, were acts of terrorism.
  Sources: Premium Times, Court of Appeal ruling (opened):
  https://www.premiumtimesng.com/regional/ssouth-east/770712-breaking-appeal-court-affirms-ipobs-proscription-as-terrorist-group.html ;
  UK Home Office country note, April 2026 (opened):
  https://www.gov.uk/government/publications/nigeria-country-policy-and-information-notes/country-policy-and-information-note-separatist-groups-in-the-south-east-nigeria-april-2026-accessible ;
  Al Jazeera on the Kanu verdict (opened):
  https://aljazeera.com/news/2025/11/20/nigeria-convicts-separatist-leader-nnamdi-kanu-on-terrorism-charges ;
  ThisDay, 21 September 2017 (search result):
  https://www.thisdaylive.com/2017/09/21/court-formally-proscribes-ipob-designates-it-terrorist-organisation/
* **Eastern Security Network (ESN), IPOB's armed wing:** no separate court order found; the army and the DSS call it a
  terrorist or illegal group, and it is likely to be treated as part of IPOB (our inference). Source: UK Home Office
  note above.
* **Simon Ekpa and 13 IPOB-linked people and firms:** designated "terrorism financiers" (asset freezes) by Nigeria's
  Sanctions Committee, approved by the President, on 6 March 2025. Separately, a court in Finland convicted Mr Ekpa of
  taking part in a terrorist group and inciting crimes for terrorist purposes; the appeal court cut his sentence to
  four years and the verdict is not final. Sources: UK Home Office note above; Yle (opened): https://yle.fi/a/74-20251630
* **MASSOB:** banned and membership illegal, but not proscribed as a terrorist group (UK Home Office note above, which
  cites conflicting reports; no date for the ban found).
* **Yoruba Nation campaigners, Niger Delta Avengers and MEND:** no proscription or terrorist designation found (Yoruba
  Nation not fully checked: search budget ran out).

### Cameroon
* **SCNC and the Anglophone Civil Society Consortium:** banned by ministerial order on 17 January 2017 (Wikipedia,
  opened, citing CRTV): https://en.wikipedia.org/wiki/Cameroon_Anglophone_Civil_Society_Consortium
* **Ambazonia armed groups:** no formal terrorist listing found, but Cameroon has tried journalists before military
  courts on terrorism and secession charges (below). Abroad, an Ambazonia leader faces trial in Norway for incitement
  over social-media statements, and two leaders were reported indicted in the United States in 2025.

### Algeria
* **MAK (Movement for the Self-Determination of Kabylie): designated terrorist** by Algeria in 2021 (May according to
  Wikipedia citing the US State Department; June according to Amnesty International). Amnesty reports Algeria uses
  Penal Code article 87 bis to prosecute activists and journalists on terrorism charges, including over MAK links.
  Source (opened): https://www.amnesty.org/en/latest/news/2023/01/algeria-mass-death-sentences-marred-by-unfair-trials-torture-claims/

### Ethiopia
* **Oromo Liberation Army (OLA, "OLF-Shene"): designated terrorist** by parliament on 6 May 2021; no lifting found.
* **TPLF:** designated terrorist in May 2021, **removed on 22 March 2023**; no new designation found.
* **ONLF:** removed from the list of banned movements in 2018.
  Sources (opened): https://www.aljazeera.com/news/2021/5/1/ethiopia-to-designate-tplf-olf-shene-as-terror-groups ;
  https://en.wikipedia.org/wiki/Oromo_Liberation_Army ; https://en.wikipedia.org/wiki/Tigray_People%27s_Liberation_Front

### Other countries
* **Kenya, Mombasa Republican Council:** declared illegal, then the ban was lifted by the High Court in Mombasa
  (reported 25 July 2012). Later rulings not checked.
* **Namibia, United Democratic Party (Caprivi):** meetings declared illegal from 1 September 2006; 30 people convicted
  of high treason in 2015 over the 1999 attack.
* **Zambia, Barotse Patriotic Front:** reported banned around 1999 (Wikipedia, no citation).
* **Uganda, Rwenzururu:** terrorism, treason and murder charges against the king and 218 others were withdrawn on
  13 June 2023 after an amnesty (Daily Monitor, opened).
* **Not designated, as far as we found:** MFDC in Senegal (peace deal February 2025), FLEC in Angola, the Polisario
  Front (only a proposed US bill), the Cape Independence Party in South Africa (a registered party that holds a Cape
  Town council seat).
* **Not established (not checked to a conclusion):** Mali's position on the Azawad groups, Bakassi groups, Uamsho in
  Zanzibar, Libya's federalists.

### International lists
* **UK proscribed list** (GOV.UK, updated 7 July 2026, opened) and **US Foreign Terrorist Organizations** (checked via
  Wikipedia because the State Department site refused us): none of these movements is listed; the African groups on
  them are jihadist groups.
* **UN:** in 2006 the Security Council sanctioned four individuals over Darfur, two of them rebel commanders; that is
  not a terrorist listing of any group. The EU list and the UN consolidated list were **not checked on their official
  pages** (the sites refused automated access).

## Legal risks

* **Nigeria's Terrorism (Prevention and Prohibition) Act 2022** (read in full to section 75, opened:
  https://lawcarenigeria.com/terrorism-prevention-and-prohibition-act-2022/). Section 13 makes it an offence, with at
  least 20 years in prison, to give "support" to a terrorist group, and defines support to include spreading
  "terrorist information" through the internet or print, and giving "information or moral assistance". Section 25
  punishes professing to belong to a proscribed group. The definition of terrorism in section 2 includes spreading
  information meant to cause panic. **We found no exemption for journalism.** We also found no case of a Nigerian
  outlet prosecuted under this Act for covering separatists. Reporting about IPOB is lawful and common in the Nigerian
  press; the risk is in repeating IPOB's messages, orders or appeals, which is why our rules forbid it.
* **Broadcasting regulator.** In May 2021 the National Broadcasting Commission fined Channels TV and Inspiration FM
  N5 million each over IPOB content (Channels for a live interview with IPOB's spokesman). Source (opened):
  https://mediarightsagenda.org/nbc-fines-two-stations-n5-million-each-for-alleged-breach-of-broadcasting-code/ . The
  NBC regulates broadcasters, not websites, but the case shows how the authorities read such content.
* **Cybercrimes Act, section 24** (narrowed in 2024, up to three years in prison): the Committee to Protect Journalists
  counts at least 25 journalists prosecuted under the Act before 2024 and five since (opened:
  https://cpj.org/2025/11/3-nigerian-journalists-detained-on-cybercrime-allegations-despite-reform/).
* **Blocking.** Pro-Biafra websites have been blocked in Nigeria since 2017 (UK Home Office note above). A site seen
  as amplifying separatists could be blocked.
* **Other countries.** Cameroon jailed journalists Mancho Bibixy, Thomas Awah Junior and Tsi Conrad through a military
  court in 2018 (terrorism convictions overturned in 2021; still imprisoned as of early 2026), and journalist Samuel
  Wazizi died in military custody in 2019 (CPJ, opened: https://cpj.org/data/people/mancho-bibixy/ ,
  https://cpj.org/data/people/samuel-wazizi/). Five journalists have been held in Ethiopia since 2023 on terrorism
  charges over reporting on the Amhara region (CPJ, opened:
  https://cpj.org/2026/08/in-ethiopia-5-journalists-pressured-to-apologize-for-terrorism-to-win-release/). These
  matter if the site ever uses correspondents in those countries; the automated newsroom has none.

## Reputational risks

* Readers may see a section named "Autonomist Movements" as taking sides, especially on Biafra. The page says we do
  not, and every story must carry the government's position where it is reported.
* A machine-written list with a mistake in it (a movement that does not exist, or a lawful party labelled
  separatist) would damage trust. That is why the public page leaves out organisation names and says the list needs
  checking.
* Using local outlets means using some state-owned media; the newsroom is told never to let a state outlet confirm its
  own government's claims, and to name exile and foreign-run outlets as such.

## How the guardrails work
(This describes the 11 December design. For the movements desk of 12 December, see "What the server enforces" above;
the rules box on the page no longer exists.)

* **On the server** (checked on every submission and again before publication; the newsroom cannot turn them off):
  movement stories are refused in every section while the switch is off, and when it is on they must be marked, need
  every claim and every quotation on two different websites, the neutrality checklist and no opinion, and wait for a
  person's approval. Websites run by a movement (those on the server's list) are refused as sources in every story.
  The server cannot judge independence beyond that list, fairness, balance, or statements made in the body without a
  listed claim.
* **In the newsroom instructions**: `newsroom-plugin/skills/editorial-style/references/autonomist-movements.md`
  (neutral wording, statements attributed and confirmed by an independent source, the other side included, bans
  stated, no calls to violence, recruitment or fundraising repeated, no links to movement material, no flags, emblems,
  uniforms or rally material as cover photos). The newsroom's verifier checks six points before anything is filed.
* **On the page**: the rules box on `/autonomist-movements` tells readers the same, including the photo rule.
