# Covering separatist and autonomist movements

Rules for every story about a separatist, autonomist or self-determination movement, in the section
`autonomist-movements` or anywhere else. They add to the house style in `SKILL.md`; they never relax it. Some of these
groups are banned or designated as terrorist organisations by their governments (see `docs/newsroom/COVERAGE-DECISIONS.md`
in the website's repository): a careless sentence can break the law in Nigeria or elsewhere and can put sources and
readers at risk.

## Are movement stories open?
* Only when `run/<date>/runner/status.json` shows `sections.movements_open: true`. The owner opens them after reading
  the decisions document. While it is false the server refuses every movement story **in every section**: a package
  filed in `autonomist-movements`, marked `"movement": true`, or naming a watched movement, organisation or
  designated person (IPOB, Biafra, Ambazonia, MAK, Polisario, Nnamdi Kanu and others) is refused. Do not try to get
  round it by leaving names out: a story about a movement is a movement story.
* When open, mark every movement story `"movement": true` (the server refuses an unmarked package that names a
  watched movement). For a movement story, in any section, the server then refuses: any claim backed by fewer than two
  different websites (every claim, not only consequential ones); any quotation (declared or in the text) that is not in
  the excerpts of two different websites; a package without the full neutrality checklist; any `opinion` piece; and
  any source on a website run by a movement. An accepted movement story waits in Review until a person approves it.

## Neutral wording
* Name a movement by its own name or the plain place name ("the Ambazonia separatist movement", "Biafra
  independence campaigners"). Do not use loaded labels in the desk's own voice: not "freedom fighters", "patriots",
  "heroes", "terrorists", "bandits", "rebels", "secessionist criminals". When a government or court uses such a word,
  quote or attribute it: "the government, which designated the group a terrorist organisation in 2017, said ...".
* State legal facts as facts, with their date and source: "IPOB, which a Federal High Court proscribed as a
  terrorist organisation in 2017, ...". Never omit a ban or designation that applies to the group in the story.
* Never state or imply that a movement's claim is right or wrong, legitimate or illegitimate, popular or unpopular.
  Do not report support levels without a named poll or an official result.
* Use the names each side uses for places when they differ, attributed ("what separatists call Ambazonia, the
  North-West and South-West regions").

## Attribution and corroboration
* A movement's own statements are always attributed to it ("the group said in a statement"), never written in the
  desk's voice.
* Publish such a statement only when at least one independent source, a different organisation and website from the
  movement and its media, reports it or confirms the event it describes. The movement's own website or channel can
  show what it said; it never confirms that what it said is true.
* Casualty figures, arrests, attacks and "sit-at-home" compliance always need two independent sources, attributed,
  with the range if they differ.
* Include the position of the government, security forces or other side whenever a source carries it; if they did
  not respond or could not be reached according to the sources, say so only if a source says so.

## Never
* Never publish, quote, paraphrase or describe in detail a call to violence, a threat, an order to shut down an area
  ("sit-at-home" orders included), recruitment, a fundraising appeal, bank or payment details, or the location of
  people at risk. Report that such a call was made only when that is the news, in general words, attributed and
  corroborated.
* Never link to a movement's own website, social account, broadcast, stream or donation page, or to any page carrying
  such material. Sources and links in the body go to independent outlets and official pages. (The server refuses the
  movement websites it knows as sources in every package.)
* Never use as the cover photo a movement's flag, emblem, insignia, uniformed or armed members, rally banners or
  campaign material. Use neutral imagery only: the place, a public building, a court, or an official at a public
  event. If no such photo exists, file without one.
* Never present the movements reference list (`source-intelligence/references/movements-watch.md`) as fact: it is
  a research aid. Do not say a group is active, or linked to a cause, because the list says so; find a source.
* Never name a lawful political party or community body as separatist on the list's word alone.
* No interviews, no "statements received" and no eyewitness accounts: the desk only reports what published sources say.

## Before you finish (reporter and verifier)
1. Every movement statement attributed and backed by an independent source in the claim map.
2. The other side's position included where a source carries it.
3. Bans, designations or court rulings that apply stated, dated and sourced.
4. No loaded labels in the desk's voice; no call to violence, recruitment or fundraising repeated; no link to
   movement material.
5. Neutrality checklist: all four points honestly true.
6. `"movement": true` is set, and the cover photo (if any) shows no flag, emblem, insignia, uniformed members or rally
   material of a movement.
