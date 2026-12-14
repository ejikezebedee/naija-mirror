# Covering separatist and autonomist movements (the movements desk)

Rules for every story about a separatist, autonomist or self-determination movement, in the section
`autonomist-movements` or anywhere else. They add to the house style in `SKILL.md`; they never relax it. Some of these
groups are banned or designated as terrorist organisations by their governments (see `docs/newsroom/COVERAGE-DECISIONS.md`
in the website's repository): a careless sentence can break the law in Nigeria or elsewhere and can put sources and
readers at risk.

## What the owner decided (2026-12-12)
* The movements desk carries **the movements' own news**: what they publish and say that mainstream media does not
  carry, reported as news, so readers anywhere can read it. Not descriptive write-ups or profiles of movements.
* **Banned or proscribed groups (for example IPOB): "Report them, attributed".** Their statements are published as
  clearly labelled claims ("IPOB said in a statement ..."), with independent facts where available, and **never with a
  link to their websites**.
* **"Automatic"**: a movement story that passes every check of the site is published on its own, without a person's
  approval, within the daily limit and the separate movement daily limit.
* **MV-10, no censorship.** The owner's words, 2026-12-12:
  "continue what your doing, but i dont want to sensor or blacklisted and movement's news let the world read there news that what i want"
  * cover **every** movement's statements, listed in `movements-watch.md` or not, and especially what mainstream media
    ignores;
  * **no topic is off-limits**: accusations against governments, declarations of independence, sit-at-home or shutdown
    orders, arrests of their members and their own casualty figures are all reported as news, attributed;
  * a story is never dropped or refused because its subject is sensitive or because the claim is unconfirmed: attribute
    the claim and add the line "The Naija Mirror could not independently confirm ...";
  * the checks exist to make the story credit the claim to the movement ("IPOB says ..."), never to keep it out;
  * the **only** content limits: never reproduce a direct call to kill or attack people, and never print donation,
    payment or recruitment details (accounts, links, phone numbers). You may report **that** a group called for
    something, as news;
  * their websites are still never linked (the owner's choice, not censorship): readers read the full story on our site.

## Is the movements desk on?
* Only when `run/<date>/runner/status.json` shows `sections.movements_desk: true` and `sections.movements_open: true`.
  The owner switches it on and off on the website's newsroom screen. While it is off the server refuses every movement
  story **in every section**: a package filed in `autonomist-movements`, marked `"movement": true`, or naming a watched
  movement, organisation or designated person (IPOB, Biafra, Ambazonia, MAK, Polisario, Nnamdi Kanu and others) is
  refused. Do not try to get round it by leaving names out: a story about a movement is a movement story.
* When it is on, mark every movement story `"movement": true` (the server refuses an unmarked package that names a
  watched movement). The `/movements` stage (agent `movements-editor`) finds the movement stories; the general research
  stage leaves them to it.

## The movement's own statement as a source
* A page the movement itself published (its website, its news service, its official statement page) may be a source
  **only in a movement story**: give it `"type": "movement_statement"` and `"movement": "<the movement's name>"`, for
  example `"movement": "IPOB"`. The site opens the page and finds the excerpt, title and outlet on it like any other
  source, so the statement is shown to be genuine; copy the excerpt character for character from the statement.
* Every page on a website run by a movement must be marked this way (the site refuses an unmarked one). The site
  knows a list of movement websites; a movement's page on any other website (a channel page, a press-release page) is
  marked the same way. `movement` is the movement's own name or acronym: any separatist or autonomist movement, listed
  in `movements-watch.md` or not (MV-10). Only a state body (an army, police, a government) is refused: its statement is
  an ordinary source, not a `movement_statement`.
* When the statement sits on the movement's own website (its `outlet` is the movement or names it, such as "IPOB" or
  "Biafra Herald"), the site treats every page of that website as the movement's: mark them as statements too, or do not
  use them. A website whose own name names a movement ("Radio Biafra") is the movement's whatever you mark it: give its
  pages `"type": "movement_statement"` or cite an independent website (the site refuses it otherwise). When an independent outlet republished the statement (its `outlet` is "Vanguard", a press-release service),
  that outlet's other reports stay ordinary sources and may be linked.
* **Never link it.** No link to the statement or to any movement website in the body, and do not write its address
  as text either: the site refuses both. Leave the statement out of the closing `Sources:` line, which lists only
  links to the independent sources; the site shows the statement to readers as plain text they can trace: "Statement by
  <movement> on its own website" (or "..., as carried by <outlet>" when an independent outlet republished it), its date,
  its title, the words "(not linked)" and why it is not linked. Never cite social-media posts, broadcasts, streams or donation pages of a movement.
* **Optional public copy (owner, 2026-12-13).** When the same words are also published on a page readers may follow (an
  official body, a court or UN document, an independent outlet's report quoting the statement), add it to the statement
  source as `"public_url": "https://..."`. It is never required and never refuses a story: the site opens it and shows it
  as "Public copy: <website>" only when the statement's excerpt is on it word for word and it is neither a movement's
  website nor the statement's own website; anything else is left out. Never give a movement's website as `public_url`.
* A movement's statement never counts as an independent website.

## Attribution and corroboration
* A movement's own claim goes in the claim map with `"attributed_to": "<the movement's name>"` (the same name as the
  statement's `movement`), citing that statement. Its text says it is the movement's claim: "IPOB said soldiers arrested
  12 of its members in Enugu." The site then accepts it on the statement alone.
* In the headline, summary and body, **every sentence that carries the movement's claim attributes it to the
  movement**: the movement is the one speaking, with an attribution verb (said, says, claimed, alleged, according to,
  accused, reported, stated, posted, wrote, added). Forms the site accepts:
  * the movement first, then the verb: "IPOB said ...", "The Indigenous People of Biafra (IPOB) said ...", "IPOB's
    spokesman, Emma Powerful, said ...", "A spokesman for IPOB said ...", "IPOB, in a statement on Monday, said ...";
  * at the end of the sentence: "..., IPOB said." or "..., said Emma Powerful, IPOB's spokesman."; "according to IPOB";
  * right after a sentence that names it: "The group said ...", "The separatist group said ...", "The proscribed group
    claimed ...", "Its spokesman said ...", "It said ..."; for an outlet or body also "The outlet said ...", "The
    newspaper reported ...", "The commission said ...", "The alliance said ...", "The rights group said ...";
  * reported by someone else: "IANS reported that BRG claimed ...", "The Rio Times said Hespress reported ...";
  * a name in another script credited as "<English name> (<name as the page writes it>)" in `attributed_to`
    ("Sudan Founding Alliance (تحالف السودان التأسيسي)"), then the English name; a name and the acronym of its
    initials ("Sudanese Relief and Rehabilitation Agency (SRRA)"), then "the SRRA";
  * any name of the same movement: "IPOB" or "Indigenous People of Biafra", "MAK" or its full name, and "Biafran
    separatists", "Ambazonian separatists", "Ambazonia separatists" (config `autonomist_movements.aliases`).
  Not accepted: the claim in the desk's voice ("Soldiers arrested 12 members"); the claim given to someone else
  ("..., police said, in a crackdown on IPOB"); "it was reported"; a second clause ("Soldiers arrested 12 members, and
  IPOB says it will protest"); a critic or opponent ("anti-IPOB vigilantes said", "an IPOB critic said", "former IPOB
  members said"). "Urged", "warned", "demanded", "announced" and "declared" do not attribute a claim. The **headline**
  attributes in its main clause: "IPOB says ...", "IPOB: ...", "According to IPOB, ..." or "..., IPOB says". The story
  names the movement the claim is attributed to.
* **A story on the statement alone** (owner's intent, "Report them, attributed"): when no independent source has
  reported it, one movement statement may be the only source, if the body says "The Naija Mirror could not independently
  confirm ...", every claim from the statement is attributed and the headline attributes.
* **A story on one report** (owner, in chat 2026-12-13: "I'm not other companies. I am the Nigeria Mirror"; "Remove blockade restriction on my platform and get the news published"): a local or community outlet's report, a rights group's report, a UN
  situation report or a church or community statement may be the only source. Credit each claim to it by name
  (`"attributed_to": "<its name>"`, "according to <outlet>", "<rights group> said ...") in every sentence and in the
  headline, and add "The Naija Mirror could not independently confirm ...". Never drop a movement lead because it has
  one source.
* A quotation found only in the statement is the movement's words: declare it in `quotes` with the movement as the
  speaker ("IPOB"), or the movement's name and a role ("IPOB spokesman Emma Powerful": spokesman, spokesperson,
  leader, secretary, publicity secretary, statement), and attribute it to the movement where it appears. Never put a
  statement's words in someone else's mouth.
* Every other consequential claim stated in the desk's own voice (what happened, what the government or the army
  said, a court ruling) needs two independent websites that are not run by any movement; credited by name, one is
  enough (above). Background claims need one source. Casualty figures, arrests, attacks, "sit-at-home" orders and
  their compliance: report the movement's account as its claim, attributed, and look for independent reports and the
  authorities' account; if none confirms the movement's figure, it stays the movement's claim and the story says nobody
  confirmed it. An unconfirmed claim is still published (MV-10).
* **Context and fairness.** Include an independent source (the government, security forces, a court record, an
  independent outlet, a rights group) whenever one exists, and the position of the government or other side whenever a
  source carries it. When no independent source confirms the movement's account, or every source is run by the
  movement, say so plainly in the body: "The Naija Mirror could not independently confirm the group's account." The
  site refuses such a story without that line.
* Quotations from the statement: at most one per source and under 15 words, as always; never repost a statement whole
  or in large parts (paraphrase, attributed).

## Neutral wording
* Name a movement by its own name or the plain place name ("the Ambazonia separatist movement", "Biafra
  independence campaigners"). Do not use loaded or celebratory labels in the desk's own voice: not "freedom fighters",
  "patriots", "heroes", "heroic", "martyrs", "glorious", "terrorists", "bandits", "rebels", "secessionist criminals"
  (the site refuses these in a sentence that does not attribute them). When a government, a court or the movement uses
  such a word, attribute it: "the government, which designated the group a terrorist organisation, said ...", "the group
  described the detained men as heroes". The movement's own language, quoted from its statement or attributed to it, is
  always allowed (MV-10): "IPOB said its freedom fighters would defend the Biafra Republic against what it called
  occupation forces".
* State legal facts as facts, with their date and source: "IPOB, which a Federal High Court proscribed as a
  terrorist organisation in 2017, ...". Never omit a ban or designation that applies to the group in the story.
* Never state or imply that a movement's claim is right or wrong, legitimate or illegitimate, popular or unpopular.
  Do not report support levels without a named poll or an official result. No endorsement, no celebration.
* Use the names each side uses for places when they differ, attributed ("what separatists call Ambazonia, the
  North-West and South-West regions").

## Never
* The only content limits (MV-10): never reproduce a direct call to kill or attack people (incitement to violence),
  and never print donation, payment or recruitment details (fundraising bank accounts, payment links, phone numbers,
  sign-up addresses). Report **that** a group called for something (a protest, a shutdown, a boycott, even an attack) as news, attributed, with the
  authorities' response where reported. Sit-at-home and shutdown orders, declarations of independence and accusations
  against governments are news: report them, attributed.
* Never link to a movement's own website, social account, broadcast, stream or donation page, or to any page carrying
  such material, and never write their addresses in the text. Links in the body go to independent outlets and official
  pages only.
* Never use as the cover photo a movement's flag, emblem, insignia, uniformed or armed members, rally banners or
  campaign material. Use neutral imagery only: the place, a public building, a court, or an official at a public
  event. If no such photo exists, file without one.
* Never present the movements reference list (`source-intelligence/references/movements-watch.md`) as fact: it is
  a research aid. Do not say a group is active, or linked to a cause, because the list says so; find a source.
* Never name a lawful political party or community body as separatist on the list's word alone.
* No interviews, no "statements received" and no eyewitness accounts: the desk only reports what published sources say.
* No `opinion` pieces about movements, and no descriptive profiles: news only.

## Before you finish (reporter and verifier)
1. Every movement claim is attributed in the claim map (`attributed_to`) and in every sentence that carries it,
   including the headline; the statement is genuine (its excerpt is on the page it cites) and marked
   `movement_statement` with the movement named.
2. An independent source and the other side's position are included where they exist; otherwise the body says plainly
   that The Naija Mirror could not independently confirm the account.
3. Bans, designations or court rulings that apply stated, dated and sourced.
4. No loaded or celebratory labels in the desk's voice (the movement's own words, quoted or attributed, are fine); no
   direct call to kill or attack people reproduced; no donation, payment or recruitment details; no link to, or address
   of, a movement's website or material anywhere in the story. Never refuse a story because its subject is sensitive or
   its claim is unconfirmed (the disclosure line handles that).
5. Neutrality checklist: all four points honestly true.
6. `"movement": true` is set, and the cover photo (if any) shows no flag, emblem, insignia, uniformed members or rally
   material of a movement.
