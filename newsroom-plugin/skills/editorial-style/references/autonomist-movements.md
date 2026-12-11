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
  marked the same way.
* **Never link it.** No link to the statement or to any movement website in the body, and do not write its address
  as text either: the site refuses both. Leave the statement out of the closing `Sources:` line, which lists only
  links to the independent sources; the site shows the statement to readers as "Statement by <movement> (not linked)"
  with its date. Never cite social-media posts, broadcasts, streams or donation pages of a movement.
* A movement's statement never counts as an independent website.

## Attribution and corroboration
* A movement's own claim goes in the claim map with `"attributed_to": "<the movement's name>"` (the same name as the
  statement's `movement`), citing that statement. Its text says it is the claim: "IPOB said soldiers arrested 12 of its
  members in Enugu." The site then accepts it on the statement alone.
* In the headline, summary and body, **every sentence that carries the movement's claim attributes it**: "said",
  "claimed", "alleged", "according to the statement". Never write the claim in the desk's voice ("Soldiers arrested 12
  members" is refused). The **headline** of a story that carries a movement's claim attributes it too ("IPOB says ...",
  "Ambazonia separatists claim ..."). The story names the movement the claim is attributed to.
* Every other claim (what happened, what the government or the army said, a court ruling) needs two independent
  websites that are not run by any movement, as before. Casualty figures, arrests, attacks and "sit-at-home" compliance:
  look hard for independent reports and the authorities' account; if none confirms the movement's figure, it stays the
  movement's claim, attributed, and the story says nobody confirmed it.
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
  described the detained men as heroes".
* State legal facts as facts, with their date and source: "IPOB, which a Federal High Court proscribed as a
  terrorist organisation in 2017, ...". Never omit a ban or designation that applies to the group in the story.
* Never state or imply that a movement's claim is right or wrong, legitimate or illegitimate, popular or unpopular.
  Do not report support levels without a named poll or an official result. No endorsement, no celebration.
* Use the names each side uses for places when they differ, attributed ("what separatists call Ambazonia, the
  North-West and South-West regions").

## Never
* Never publish, quote, paraphrase or describe in detail a call to violence, a threat, an order to shut down an area
  ("sit-at-home" orders included), recruitment, a fundraising appeal, bank or payment details, or the location of
  people at risk. Report that such a call was made only when that is the news, in general words, attributed, with the
  authorities' response where reported.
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
4. No loaded or celebratory labels in the desk's voice; no call to violence, recruitment or fundraising repeated; no
   link to, or address of, a movement's website or material anywhere in the story.
5. Neutrality checklist: all four points honestly true.
6. `"movement": true` is set, and the cover photo (if any) shows no flag, emblem, insignia, uniformed members or rally
   material of a movement.
