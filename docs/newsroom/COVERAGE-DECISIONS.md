# Global coverage: decisions for the owner

Written 11 December 2026 for the owner, in plain English. Nothing in this document has been published, and nothing
on the branch `feature/global-coverage` is live. This is not legal advice: it is what we found in published sources,
so that you and, ideally, a Nigerian media lawyer can decide.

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
