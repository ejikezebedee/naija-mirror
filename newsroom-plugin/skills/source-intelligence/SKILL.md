---
name: source-intelligence
description: Which Nigerian, African and international sources The Naija Mirror trusts and how much, how to treat state media, and the world-coverage rotation. Use when discovering stories or choosing sources.
---

# Source intelligence

Tiers guide trust; every story still needs two independent sources and the verification protocol, except movement stories and the Igbo sections, where one source credited by name is enough (owner, 2026-12-13; `newsroom-package`). A source's tier never replaces opening and reading it.

## Tier 1 — primary and official (best for facts and figures)
Federal and state government sites (`*.gov.ng`), National Assembly (nass.gov.ng), Presidency statements, INEC (inecnigeria.org), CBN (cbn.gov.ng), NBS (nigerianstat.gov.ng), NCDC (ncdc.gov.ng), courts and law reports, EFCC/ICPC releases, NGX (ngxgroup.com), company filings; AU, ECOWAS, UN agencies, WHO, IMF, World Bank; foreign governments' official sites. Official sources speak for themselves: attribute ("the CBN said"), do not treat as independent confirmation of their own claims. Many of these publish documents as PDF files; a package may cite only web pages (HTML), so cite their press-release or news pages, never the PDF itself.

## Tier 2 — established news organisations with editorial standards
Nigeria: Premium Times, Channels TV, The Punch, Vanguard, The Guardian (Nigeria), BusinessDay, The Cable, Daily Trust, ThisDay, Leadership, Nairametrics (business), News Agency of Nigeria (state wire — attribute as NAN), Arise News, HumAngle (conflict), Foundation for Investigative Journalism.
Africa: Reuters/AFP/AP Africa desks, BBC Africa, Africa News, The East African, Daily Maverick, Nation (Kenya), Mail & Guardian, RFI Afrique, Jeune Afrique, Agence de presse africaine.
World: Reuters, Associated Press, AFP, BBC, Al Jazeera, DW, France 24, The Guardian, Financial Times, Bloomberg, The New York Times, Washington Post, NHK World, Yonhap, The Hindu, Dawn, South China Morning Post, Kyiv Independent, Meduza (independent Russian).

## Tier 3 — use only as leads, confirm elsewhere
Smaller blogs and aggregators (e.g. Legit.ng, Linda Ikeji, Information Nigeria), sports sites (Complete Sports, acceptable for sports facts with a second source), press-release wires, social media posts by verified official accounts (primary for "X said", not for facts about others).

## Never
Satire sites, content farms, sites that copy others wholesale, anonymous blogs, AI-generated news sites, partisan campaign sites as fact sources (only as "the campaign said").

## State media
For Russia, Belarus, China, North Korea, Iran and similar, state media (TASS, RIA, Xinhua, CGTN, KCNA, IRNA) may be used only to report what that government says — always named: "Russian state news agency TASS reported" — plus at least one independent source for any fact.

## World rotation
World gets 4 to 6 stories a day, rotating so each region appears at least every second day (check `NEWSROOM-LOG.md`): Russia and Belarus; China, Japan, the Koreas; South Asia; the Middle East incl. Iran, Iraq, Syria, Turkey; Europe; South America; the Caribbean; the US and others when major. The Sahel (Burkina Faso, Mali, Niger) at least every second day, filed under Africa.

## Local outlets and the daily coverage rotation (global coverage, owner's request of 2026-12-11)
The owner wants news from every African country's own local outlets, "news that is not making it out", plus direct English-language news from Asia and the Americas.
* Local outlets per place, with language, English availability, ownership notes and whether the address was confirmed: `references/outlets-africa.md` (54 countries, Western Sahara and the territories named in the movements list), `references/outlets-asia.md`, `references/outlets-americas.md`. Prefer them to international media for news from those places; the tiers above still apply (a local outlet is a lead or a Tier 2 source on its own merits, state outlets follow the state-media rule). An address marked **unconfirmed** must be opened and checked before use. An outlet marked **hold: never a source** is never cited: leave it out and find the story elsewhere (the runner does not submit a story citing a held outlet). An outlet marked **caution** may be a lead source, but credit it by name and corroborate its claims under the house rules: a state-owned or state-linked outlet speaks for its government (state-media rule), a party-linked or partisan outlet's claims are attributed to it, an aggregator is not the source (find and credit the original report), and an opinion-heavy outlet's views are labelled as its views, not stated as fact. Caution never on its own makes a story fail: a story that otherwise qualifies goes ahead with the credit and corroboration. The machine-readable registry is `references/outlet-registry.json`; the pages are generated from it by `bin/nm-coverage.mjs`.
* Daily rotation: `references/coverage-rotation.md` names, for each day of the month, the African, Asian and American places and the movement groups to look at that day, so every one is looked at each month. Nigeria is every day. It adds to the world rotation above.
<!-- igbo-desk: begin (owner's request of 2026-12-12) -->
* Igbo beat, every day: `references/igbo-beat.md` (watch topics, sub-sections, outlets to read first), generated from `references/igbo-beat.json` by `bin/nm-coverage.mjs`.
<!-- igbo-desk: end -->
* Movements: `references/movements-watch.md` is the owner's list of movements by country, a research aid only. Every movement story follows `editorial-style/references/autonomist-movements.md`, is marked `"movement": true`, and is filed only by the movements desk while `status.json` shows `sections.movements_desk: true` and `sections.movements_open: true`. A page on a website run by a movement is a source only in a movement story, as `"type": "movement_statement"` naming the movement, and is never linked (the server refuses an unmarked one on the movement websites it knows, and every such page in any other story).
* Sections: Asia and Americas stories go to `asia` or `americas` (sub-sections of World), African ones to `africa`; set the package's `countries` to the places the story is about (the slugs shown in the headings of these pages, at most 3; a place shown without a slug is not a value).

<!-- excerpts: begin (run of 2026-12-12: 26 of 33 candidates dropped) -->
## Outlets that refuse fetches (`references/server-reachability.md`)
Some websites refuse WebFetch or the server's own fetch (G1) with HTTP 403, and a package built on them is lost. As of 2026-12-12: the server is refused by dawn.com and techpoint.africa, so never cite a page on those domains; WebFetch was refused by channelstv.com, deccanherald.com, bleepingcomputer.com and crisisgroup.org, so look first for the same report on another outlet (the reference lists the usual alternatives and the domains already seen working on the server), and cite one of those four only if WebFetch opens the page and gives you its exact excerpt and headline this time. A fact you could not take from an openable page needs the usual sources elsewhere (two websites for a consequential claim, G3; in movement stories and the Igbo sections one, credited by name), or it is left out.

## Finding the second source (before you drop a story as single-source)
A story is not single-source until you have run at least these three searches, each from a different angle:
1. The names, the place and the key figure together (for example `Eutelsat OneWeb Congo capacity December 2026`).
2. The same in the place's own language (French for Francophone Africa, Portuguese for Lusophone Africa and Brazil, Spanish for Latin America, Arabic for North Africa and the Middle East): local outlets often carry what international media does not.
3. The acting body's own web page: the government's, regulator's, court's, company's or organisation's press or news page (imf.org press releases, pencom.gov.ng, cbn.gov.ng, a company newsroom), never a PDF.

For a claim that is itself a statement ("the IMF said ...", "PenCom announced ..."), the body's own page is one source and the claim stays attributed to the body in every sentence that carries it (Tier 1 above: official sources speak for themselves and never confirm their own claims as fact). A second source is an outlet that did its own reporting **on that figure or fact**: it confirms that figure or fact from something other than the release (its own interview, data, document or reporter at the event); added reactions or background do not make a rewritten release independent on the figure. An article whose only basis for the figure is the body's own release or statement, even rewritten in the outlet's own words, and wire copy reprinted by several sites, are the same source as the release (`verification-protocol` section 1). A consequential claim (money, statistics, deaths ...) resting on such a single origin is left out, or the story is dropped. If the three searches find no second independent website, the drop is correct. Exception, movement stories and the Igbo sections (owner, 2026-12-13): keep the claim, credited to that body or outlet by name in every sentence and the headline, with the line "The Naija Mirror could not independently confirm ..." (`newsroom-package`, "One credited source is enough").
<!-- excerpts: end -->

