<?php

/*
 * The "Autonomist Movements" section's reference list (owner's request of 2026-12-11). Country => movements, in the
 * owner's order. Each description was written by The Naija Mirror, in neutral words, from the Wikipedia article
 * "List of active separatist movements in Africa" (revision 1390395796 of 9 December 2026, CC BY-SA 4.0); the
 * Western Sahara entry from the Wikipedia article "Sahrawi Arab Democratic Republic". Organisation names are left out
 * of the descriptions on purpose: the list links some lawful political parties to these causes, and that link is not
 * verified. (The Sahrawi Arab Democratic Republic is the name of the claimed state itself, not of an organisation.)
 * The `watch` and `movement_domains` lists below are for the newsroom server only and are not shown to readers.
 *
 * Inclusion says nothing about a movement's legitimacy, size or current activity; claims and activity vary and need
 * verification (see docs/newsroom/COVERAGE-DECISIONS.md and the editorial guardrails shown on the section's page).
 *
 * `claim` is one of: independence, autonomy, self-determination (independence or autonomy), irredentism, sovereignty
 * dispute, unclear.
 */

return [

    'source' => [
        'title' => 'List of active separatist movements in Africa',
        'url' => 'https://en.wikipedia.org/wiki/List_of_active_separatist_movements_in_Africa',
        'publisher' => 'Wikipedia',
        'licence' => 'CC BY-SA 4.0',
        'licence_url' => 'https://creativecommons.org/licenses/by-sa/4.0/',
        'revision' => '1390395796',
        'revision_date' => '2026-12-09',
        'read_on' => '2026-12-11',
    ],

    // Server-side movement rules (App\Services\Newsroom\DeskSections; review of 2026-12-11). A desk package that names
    // one of these words is a movement story whatever its section: refused while the owner has not switched movement
    // stories on (NEWSROOM_MOVEMENTS_DESK), and otherwise it must say `movement: true` and meets the movement rules
    // (every claim and every quotation on two independent websites, the neutrality checklist, no opinion, a person
    // approves it before it goes live). `names` match case-insensitively at the start of a word ("Biafra" also finds
    // "Biafran"); `acronyms` match exactly, as whole words. These are separatist organisations, campaigns and the
    // people designated with them, not places: ordinary news about Tigray, Somaliland or Zanzibar is not caught, and
    // the newsroom's own instructions still require `movement: true` for any story about a movement.
    'watch' => [
        'names' => [
            'Biafra', 'Indigenous People of Biafra', 'Eastern Security Network', 'Nnamdi Kanu', 'Simon Ekpa',
            'Movement for the Actualization of the Sovereign State of Biafra', 'Yoruba Nation', 'Oduduwa Republic', 'Sunday Igboho',
            'Niger Delta Avengers', 'Movement for the Emancipation of the Niger Delta', 'Ambazonia', 'Southern Cameroons',
            'Bakassi Freedom Fighters', 'Bakassi Self-Determination Front', 'Movement for the Self-Determination of Kabylie',
            'Provisional Government of Kabylia', 'Ferhat Mehenni', 'Oromo Liberation Army', 'OLF-Shene', 'Ogaden National Liberation Front',
            'Movement of Democratic Forces of Casamance', 'Front for the Liberation of the Enclave of Cabinda', 'Polisario',
            'Sahrawi Arab Democratic Republic', 'Mombasa Republican Council', 'Pwani si Kenya', 'Caprivi Liberation Army',
            'Barotse', 'Linyungandambo', 'Mthwakazi', 'Azawad', 'Cape Independence', 'Uamsho',
        ],
        'acronyms' => ['IPOB', 'ESN', 'MASSOB', 'MEND', 'SCNC', 'MAK', 'ONLF', 'MFDC', 'FLEC', 'SADR'],
    ],

    // Other names of the same movement, for the attribution rule only (App\Services\Newsroom\MovementChecks; review
    // round 2, finding 7): a story may credit a movement's claim to any of its `names` (full name, acronym, short name),
    // or to one of its `demonyms` followed by a group word ("Biafran separatists", "Ambazonian group"; the group words
    // are in MovementChecks). Acronyms (all capitals) match case-sensitively. A movement that is not listed here is
    // matched by its own name only. This list never decides whose news is published (MV-10): any movement's statement
    // is accepted, listed or not. Rival factions are separate entries, so one faction's claim is never given to another
    // by name; a demonym ("Ambazonia separatists") can stand for any of them, which is how news reports write it.
    'aliases' => [
        ['names' => ['IPOB', 'Indigenous People of Biafra'], 'demonyms' => ['Biafran', 'Biafra']],
        ['names' => ['Biafra'], 'demonyms' => ['Biafran', 'Biafra']],
        ['names' => ['MASSOB', 'Movement for the Actualization of the Sovereign State of Biafra'], 'demonyms' => ['Biafran', 'Biafra']],
        ['names' => ['ESN', 'Eastern Security Network'], 'demonyms' => []],
        ['names' => ['Nnamdi Kanu', 'Kanu'], 'demonyms' => []],
        ['names' => ['Simon Ekpa', 'Ekpa'], 'demonyms' => []],
        ['names' => ['Yoruba Nation'], 'demonyms' => ['Yoruba Nation']],
        ['names' => ['Sunday Igboho', 'Igboho', 'Sunday Adeyemo'], 'demonyms' => []],
        ['names' => ['MEND', 'Movement for the Emancipation of the Niger Delta'], 'demonyms' => ['Niger Delta']],
        ['names' => ['Niger Delta Avengers'], 'demonyms' => ['Niger Delta']],
        ['names' => ['Ambazonia'], 'demonyms' => ['Ambazonia', 'Ambazonian']],
        ['names' => ['Ambazonia Governing Council', 'AGovC'], 'demonyms' => ['Ambazonia', 'Ambazonian']],
        ['names' => ['Interim Government of Ambazonia'], 'demonyms' => ['Ambazonia', 'Ambazonian']],
        ['names' => ['SCNC', 'Southern Cameroons National Council'], 'demonyms' => ['Southern Cameroons', 'Ambazonia', 'Ambazonian']],
        ['names' => ['Southern Cameroons'], 'demonyms' => ['Southern Cameroons', 'Ambazonia', 'Ambazonian']],
        ['names' => ['Bakassi Freedom Fighters'], 'demonyms' => ['Bakassi']],
        ['names' => ['Bakassi Self-Determination Front'], 'demonyms' => ['Bakassi']],
        ['names' => ['MAK', 'Movement for the Self-Determination of Kabylie', 'Movement for the Autonomy of Kabylie'], 'demonyms' => ['Kabyle', 'Kabylie', 'Kabylia']],
        ['names' => ['Provisional Government of Kabylia', 'Anavad'], 'demonyms' => ['Kabyle', 'Kabylie', 'Kabylia']],
        ['names' => ['Ferhat Mehenni', 'Mehenni'], 'demonyms' => []],
        ['names' => ['Oromo Liberation Army', 'OLF-Shene'], 'demonyms' => ['Oromo']],
        ['names' => ['ONLF', 'Ogaden National Liberation Front'], 'demonyms' => ['Ogaden', 'Ogadeni']],
        ['names' => ['MFDC', 'Movement of Democratic Forces of Casamance'], 'demonyms' => ['Casamance']],
        ['names' => ['FLEC', 'Front for the Liberation of the Enclave of Cabinda'], 'demonyms' => ['Cabinda', 'Cabindan']],
        ['names' => ['Polisario', 'Polisario Front', 'Frente Polisario'], 'demonyms' => ['Sahrawi']],
        ['names' => ['SADR', 'Sahrawi Arab Democratic Republic'], 'demonyms' => ['Sahrawi']],
        ['names' => ['Mombasa Republican Council', 'Pwani si Kenya'], 'demonyms' => []],
        ['names' => ['Caprivi Liberation Army'], 'demonyms' => ['Caprivi', 'Caprivian']],
        ['names' => ['Barotse', 'Barotse National Council'], 'demonyms' => ['Barotse', 'Barotseland']],
        ['names' => ['Azawad'], 'demonyms' => ['Azawad', 'Azawadi']],
        ['names' => ['MNLA', 'National Movement for the Liberation of Azawad'], 'demonyms' => ['Azawad', 'Azawadi']],
        ['names' => ['Cape Independence', 'Cape Independence Party'], 'demonyms' => ['Cape Independence']],
        ['names' => ['Mthwakazi'], 'demonyms' => ['Mthwakazi']],
    ],

    // Websites run by a movement or its government in exile. Owner decision of 2026-12-12 ("Report them, attributed"):
    // in a movement story, while the movements desk is on, a page on one of these sites may be a source of type
    // `movement_statement` (its excerpt is still fetched and found on the page, so the statement is proven genuine), but
    // it never counts as an independent website, and it is never linked: readers see "Statement by <movement> (not
    // linked)". In every other package gate G1 refuses these sites. From the Wikipedia articles on IPOB, MAK and the
    // Polisario Front (infobox and external links, read 2026-12-11) and the Sahrawi Arab Democratic Republic's news
    // agency; that each is still run by the movement is not independently confirmed. Add a site here only with a cited
    // source showing that the movement runs it.
    'movement_domains' => [
        'ipob.org', 'ipobinusa.org', 'radiobiafra.co', 'afraniman.org', 'kabylie-gouv.org', 'frentepolisario.es', 'spsrasd.info',
        // Added 2026-12-12 (movements desk). Each is the website the English Wikipedia article on the group shows for it,
        // read on 2026-12-12; that the group still runs it is not independently confirmed.
        'agovc.org',                         // Ambazonia Governing Council: infobox "Website"
        'agcfreeambazonia.org',              // Ambazonia Governing Council: External links, "Official website"
        'statehousebuea.org',                // Interim Government of Ambazonia: External links, "Official site of the Sako Ikome faction"
        'federalrepublicofambazoniagov.org', // Interim Government of Ambazonia: External links, "Official site of the Marianta Njomia faction"
        'ambazoniagov.org',                  // Interim Government of Ambazonia: External links, "Official site of the Chris Anu faction"
        'thebritishsoutherncameroons.org',   // Southern Cameroons National Council: External links, "... Official Website"
        'cabinda.org',                       // Front for the Liberation of the Enclave of Cabinda article: External links, "Official Government of Republic of Cabinda website"
        'onlf.org',                          // Ogaden National Liberation Front: infobox "Website"
        'biafranet.com',                     // MASSOB: infobox "Website" (and massob.biafranet.com, External links, "Official Site of MASSOB")
        'mnlamov.net',                       // National Movement for the Liberation of Azawad: infobox "Website"
        'capexitparty.com',                  // Cape Independence Party (a registered party): infobox "Website"
        // Seen but NOT added (unconfirmed): thescnc.org and ukscnc.co.uk (SCNC article: an archived "parent website" and a
        // UK branch), cabindanation.net and flecnoticias.com (FLEC article: archived links), capeparty.com (Cape
        // Independence Party article: not labelled official), biafraland.com (MASSOB article: a forum), oromoliberationfront.org
        // (Oromo Liberation Front article: only in citations; its External links section was not read). MFDC (Casamance)
        // and Mombasa Republican Council: no website shown on the pages read; Barotse National Council: page not found.
    ],

    // Words that take sides when the desk uses them in its own voice (gate G7, every movement story; owner decision of
    // 2026-12-12: no endorsement or celebratory language). A sentence with one of these words is refused unless the word
    // is inside a quotation or the sentence attributes it ("said", "according to", "described ... as" ...); a word inside
    // a watched name ("Bakassi Freedom Fighters") is part of the name. Matched case-insensitively as whole words.
    'loaded_terms' => [
        'freedom fighter', 'freedom fighters', 'patriot', 'patriots', 'hero', 'heroes', 'heroic', 'heroically', 'martyr', 'martyrs',
        'martyrdom', 'valiant', 'gallant', 'glorious', 'long live', 'liberation struggle', 'brave', 'courageous', 'triumph',
        'triumphant', 'victorious', 'rightful', 'illegitimate', 'bandit', 'bandits', 'terrorists', 'rebel', 'rebels', 'thugs',
        'miscreants', 'hoodlums', 'secessionist criminals', 'criminal separatists',
    ],

    // Groups shown under "Territories of other countries" on the hub (the owner's list: non-African countries with
    // territories in or near Africa). The others are African countries, plus Western Sahara.
    'outside_africa' => ['france', 'portugal', 'spain', 'united-kingdom', 'yemen'],

    // Groups that never get a per-country movement story list (/autonomist-movements/<slug>), although the place has a
    // country page since worldwide coverage (2026-12-14): their movements concern overseas territories (Reunion,
    // Mayotte, Madeira, the Canary Islands, the Chagos Archipelago), not the country itself, so a list called
    // "Autonomist Movements: Spain" would mislabel them. The address stays a 404, as it was before Europe was covered.
    'no_country_list' => ['france', 'portugal', 'spain', 'united-kingdom'],

    'countries' => [
        'algeria' => [
            'name' => 'Algeria',
            'movements' => [
                ['slug' => 'kabylia', 'name' => 'Kabylia', 'claim' => 'independence', 'description' => 'Claim for the independence of the Kabylie region in northern Algeria, home to many Kabyle Berber people.'],
            ],
        ],
        'angola' => [
            'name' => 'Angola',
            'movements' => [
                ['slug' => 'cabinda', 'name' => 'Cabinda', 'claim' => 'independence', 'description' => 'Claim for an independent Republic of Cabinda in Angola\'s Cabinda enclave, where many Bakongo people live.'],
                ['slug' => 'lunda-tchokwe', 'name' => 'Lunda-Tchokwe', 'claim' => 'self-determination', 'description' => 'Proposal for a Lunda-Tchokwe state or autonomous region in central-eastern Angola, home to Lunda-Tchokwe people.'],
                ['slug' => 'kongo-kingdom', 'name' => 'Kongo Kingdom', 'claim' => 'autonomy', 'description' => 'Call to restore the historic Kongo Kingdom within Angola, in Zaire and Uíge provinces where many Kongo people live.'],
            ],
        ],
        'botswana' => [
            'name' => 'Botswana',
            'movements' => [
                ['slug' => 'zambesia', 'name' => 'Zambesia', 'claim' => 'independence', 'description' => 'Proposal for a Zambesia state including Ngamiland in north-west Botswana, home to Masubia, MaYeyi and other river peoples.'],
                ['slug' => 'san', 'name' => 'San', 'claim' => 'autonomy', 'description' => 'Call for autonomy for the San people in Botswana\'s North-West District.'],
                ['slug' => 'bakgatla', 'name' => 'Bakgatla', 'claim' => 'self-determination', 'description' => 'Call to fully restore the Bakgatla Reserve in Kgatleng District as an autonomous region, or as an independent state, for the Bakgatla people.'],
                ['slug' => 'kalanga', 'name' => 'Kalanga', 'claim' => 'autonomy', 'description' => 'Call to set up a reserve for the Kalanga people in Botswana\'s North-East District.'],
            ],
        ],
        'cameroon' => [
            'name' => 'Cameroon',
            'movements' => [
                ['slug' => 'ambazonia', 'name' => 'Ambazonia', 'claim' => 'independence', 'description' => 'Claim for an independent Federal Republic of Ambazonia in the English-speaking former Southern Cameroons.'],
                ['slug' => 'bakassi', 'name' => 'Bakassi', 'claim' => 'independence', 'description' => 'Proposal for a Democratic Republic of Bakassi on the Bakassi peninsula, home to many Oron people.'],
                ['slug' => 'kanowra', 'name' => 'Kanowra', 'claim' => 'independence', 'description' => 'Proposal for a Kanowra state for Kanuri people, covering parts of Cameroon, Chad, Nigeria and Niger.'],
            ],
        ],
        'cabo-verde' => [
            'name' => 'Cape Verde',
            'movements' => [
                ['slug' => 'sao-vicente', 'name' => 'São Vicente', 'claim' => 'autonomy', 'description' => 'Call for autonomy for São Vicente island in Cabo Verde.'],
            ],
        ],
        'central-african-republic' => [
            'name' => 'Central African Republic',
            'movements' => [
                ['slug' => 'dar-al-kuti', 'name' => 'Dar al-Kuti (Republic of Logone)', 'claim' => 'independence', 'description' => 'Self-proclaimed Republic of Logone (Dar al-Kuti) in north-eastern Central African Republic, linked to Muslim communities.'],
                ['slug' => 'azande', 'name' => 'Azande', 'claim' => 'self-determination', 'description' => 'Call for self-determination for the Azande people in the Central African Republic.'],
            ],
        ],
        'chad' => [
            'name' => 'Chad',
            'movements' => [
                ['slug' => 'toubou', 'name' => 'Toubou', 'claim' => 'autonomy', 'description' => 'Call for autonomy for Toubou people in Chad\'s northern Tibesti, Borkou and Ennedi Ouest areas.'],
            ],
        ],
        'congo-republic' => [
            'name' => 'Republic of Congo',
            'movements' => [
                ['slug' => 'south-congo', 'name' => 'South Congo', 'claim' => 'independence', 'description' => 'Proposal for a South Congo state covering Kouilou, Niari, Bouenza, Lékoumou and Pool departments, home to many Kongo people.'],
            ],
        ],
        'dr-congo' => [
            'name' => 'DR Congo',
            'movements' => [
                ['slug' => 'katanga', 'name' => 'Katanga', 'claim' => 'unclear', 'description' => 'Separatist movement in the Katanga region of south-eastern DR Congo; the cited list gives no proposed status.'],
                ['slug' => 'kivu', 'name' => 'Kivu', 'claim' => 'independence', 'description' => 'Proposal for a Republic of Kivu in eastern DR Congo, linked on the cited list to the Bashi people.'],
                ['slug' => 'great-lakes-twa', 'name' => 'Great Lakes Twa', 'claim' => 'autonomy', 'description' => 'Call for autonomy for the Twa people of the Great Lakes region in DR Congo.'],
                ['slug' => 'kasai', 'name' => 'Kasaï', 'claim' => 'independence', 'description' => 'Call for the independence of the Kasaï region in central DR Congo, home to many Luba people.'],
                ['slug' => 'equateur', 'name' => 'Équateur', 'claim' => 'independence', 'description' => 'Call for the independence of Équateur in north-western DR Congo, home to many Mongo people.'],
            ],
        ],
        'djibouti' => [
            'name' => 'Djibouti',
            'movements' => [
                ['slug' => 'afar', 'name' => 'Afar', 'claim' => 'autonomy', 'description' => 'Call for autonomy for Afar people in Djibouti\'s northern Obock and Tadjourah regions.'],
            ],
        ],
        'equatorial-guinea' => [
            'name' => 'Equatorial Guinea',
            'movements' => [
                ['slug' => 'bioko', 'name' => 'Bioko', 'claim' => 'independence', 'description' => 'Proposal for an independent Bioko island state for the Bubi people of Equatorial Guinea.'],
                ['slug' => 'annobon', 'name' => 'Annobón', 'claim' => 'independence', 'description' => 'Proposal for a Republic of Annobón on the small island of Annobón in Equatorial Guinea.'],
            ],
        ],
        'eritrea' => [
            'name' => 'Eritrea',
            'movements' => [
                ['slug' => 'agazian', 'name' => 'Agazian', 'claim' => 'independence', 'description' => 'Proposal for an Agazian state uniting Tigrinya people of the Eritrean highlands and Ethiopia\'s Tigray Region.'],
                ['slug' => 'dankalia', 'name' => 'Dankalia', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous Dankalia in Eritrea\'s Southern Red Sea Region, or its union with Ethiopia, for Afar and Saho people.'],
            ],
        ],
        'ethiopia' => [
            'name' => 'Ethiopia',
            'movements' => [
                ['slug' => 'amhara', 'name' => 'Amhara', 'claim' => 'self-determination', 'description' => 'Call for self-determination or autonomy for the Amhara Region and Amhara people of Ethiopia.'],
                ['slug' => 'afar', 'name' => 'Afar', 'claim' => 'independence', 'description' => 'Call for the independence of Ethiopia\'s Afar Region, home to Afar people.'],
                ['slug' => 'ogaden', 'name' => 'Ogaden', 'claim' => 'independence', 'description' => 'Proposal for an independent Ogadenia in Ethiopia\'s Somali Region, or its union with Somalia.'],
                ['slug' => 'oromia', 'name' => 'Oromia', 'claim' => 'self-determination', 'description' => 'Proposal for Oromia as an independent state or autonomous area in Ethiopia.'],
                ['slug' => 'tigray', 'name' => 'Tigray', 'claim' => 'self-determination', 'description' => 'Proposal for Tigray as an independent state or autonomous area in northern Ethiopia.'],
                ['slug' => 'paanywaa', 'name' => 'Paanywaa', 'claim' => 'independence', 'description' => 'Proposal for a Paanywaa state in Ethiopia\'s Gambela Region.'],
            ],
        ],
        'gabon' => [
            'name' => 'Gabon',
            'movements' => [
                ['slug' => 'haut-ogooue-lolo', 'name' => 'Haut-Ogooué-Lolo', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous Haut-Ogooué-Lolo region in Gabon\'s south-east, home to Mbama people.'],
            ],
        ],
        'ghana' => [
            'name' => 'Ghana',
            'movements' => [
                ['slug' => 'western-togoland', 'name' => 'Western Togoland', 'claim' => 'independence', 'description' => 'Claim for an independent Western Togoland in eastern Ghana.'],
                ['slug' => 'greater-accra', 'name' => 'Greater Accra', 'claim' => 'autonomy', 'description' => 'Call for greater autonomy for Ghana\'s Greater Accra Region, home to Ga-Adangbe people.'],
                ['slug' => 'dega', 'name' => 'Dega', 'claim' => 'autonomy', 'description' => 'Call for autonomy for the Dega people in Ghana\'s Savannah Region.'],
            ],
        ],
        'kenya' => [
            'name' => 'Kenya',
            'movements' => [
                ['slug' => 'mombasa-republic', 'name' => 'Mombasa Republic', 'claim' => 'independence', 'description' => 'Proposal for an independent Mombasa Republic covering Kenya\'s former Coast Province.'],
                ['slug' => 'peoples-republic-of-kenya', 'name' => 'People\'s Republic of Kenya', 'claim' => 'self-determination', 'description' => 'Proposal for a \'People\'s Republic of Kenya\' as a state or autonomous region covering the Rift Valley, Western and Nyanza areas.'],
                ['slug' => 'north-eastern-province', 'name' => 'North Eastern Province', 'claim' => 'independence', 'description' => 'Call for independence for Kenya\'s North Eastern Province, home to many Somali people, or for its union with Somalia.'],
            ],
        ],
        'cote-divoire' => [
            'name' => 'Ivory Coast',
            'movements' => [
                ['slug' => 'ebournie', 'name' => 'Ebournie', 'claim' => 'independence', 'description' => 'Proposal for an Ebournie state in south-western and south-central Côte d\'Ivoire, linked to Bété people.'],
            ],
        ],
        'liberia' => [
            'name' => 'Liberia',
            'movements' => [
                ['slug' => 'grand-cape-mount', 'name' => 'Grand Cape Mount', 'claim' => 'independence', 'description' => 'Call for independence for Muslim communities in Liberia, centred on Grand Cape Mount County.'],
            ],
        ],
        'libya' => [
            'name' => 'Libya',
            'movements' => [
                ['slug' => 'cyrenaica', 'name' => 'Cyrenaica', 'claim' => 'self-determination', 'description' => 'Call for autonomy or statehood for Cyrenaica, the eastern region of Libya.'],
                ['slug' => 'fezzan', 'name' => 'Fezzan', 'claim' => 'autonomy', 'description' => 'Call for greater autonomy for Fezzan in south-western Libya, home to Toubou, Arab, Tuareg and Berber communities.'],
                ['slug' => 'amazigh', 'name' => 'Amazigh', 'claim' => 'autonomy', 'description' => 'Call for autonomy for Amazigh (Berber) people in Libya.'],
            ],
        ],
        'malawi' => [
            'name' => 'Malawi',
            'movements' => [
                ['slug' => 'northern-nyika-republic', 'name' => 'Northern Nyika Republic', 'claim' => 'independence', 'description' => 'Proposal for a Northern Nyika Republic in the Nyika area of northern Malawi.'],
                ['slug' => 'ngoni-kingdom', 'name' => 'Ngoni Kingdom', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous Ngoni Kingdom in Malawi\'s Mzimba District, home to Ngoni people.'],
                ['slug' => 'thyolo-and-mulanje', 'name' => 'Thyolo and Mulanje', 'claim' => 'independence', 'description' => 'Proposal for a \'United States of Thyolo and Mulanje\' in Malawi\'s Southern Region, linked to Lomwe people.'],
            ],
        ],
        'mali' => [
            'name' => 'Mali',
            'movements' => [
                ['slug' => 'azawad', 'name' => 'Azawad', 'claim' => 'self-determination', 'description' => 'Proposal for Azawad in northern Mali as a state or autonomous area, linked to Tuareg people.'],
                ['slug' => 'massina', 'name' => 'Massina', 'claim' => 'independence', 'description' => 'Proposal for a state modelled on the historic Massina Empire, linked to Fula people in central Mali.'],
                ['slug' => 'kayes', 'name' => 'Kayes', 'claim' => 'independence', 'description' => 'Proposal for a Kayes state in western Mali\'s Kayes Region, linked to Khassonké people.'],
            ],
        ],
        'mauritania' => [
            'name' => 'Mauritania',
            'movements' => [
                ['slug' => 'northern-eastern-southern-claims', 'name' => 'Northern, Eastern and Southern Mauritanian territorial claims', 'claim' => 'unclear', 'description' => 'The cited list records three proposals with few details: independence for northern Mauritania, union with Mali or autonomy for the east, and a state for Black Mauritanians in the south.'],
            ],
        ],
        'mauritius' => [
            'name' => 'Mauritius',
            'movements' => [
                ['slug' => 'rodrigues', 'name' => 'Rodrigues', 'claim' => 'self-determination', 'description' => 'Call for greater autonomy or statehood for Rodrigues island in Mauritius.'],
                ['slug' => 'agalega', 'name' => 'Agaléga', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous region for the Agaléga islands of Mauritius.'],
            ],
        ],
        'morocco' => [
            'name' => 'Morocco',
            'movements' => [
                ['slug' => 'republic-of-the-rif', 'name' => 'Republic of the Rif', 'claim' => 'independence', 'description' => 'Proposal for an independent Republic of the Rif in northern Morocco, home to Riffian Berbers.'],
            ],
        ],
        'mozambique' => [
            'name' => 'Mozambique',
            'movements' => [
                ['slug' => 'rombesia', 'name' => 'Rombesia', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous Rombesia region in northern and central Mozambique, linked to Makua and other peoples.'],
            ],
        ],
        'namibia' => [
            'name' => 'Namibia',
            'movements' => [
                ['slug' => 'caprivi', 'name' => 'Caprivi', 'claim' => 'independence', 'description' => 'Proposal for a state in Namibia\'s Caprivi Strip, named variously as Zambesia, Caprivi or Barotseland.'],
                ['slug' => 'rehoboth', 'name' => 'Rehoboth', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous Rehoboth area in central Namibia for the Baster community.'],
                ['slug' => 'juhoansi', 'name' => 'Juhoansi', 'claim' => 'autonomy', 'description' => 'Call for autonomy for the Ju|\'hoansi people in Namibia\'s Tsumkwe Constituency.'],
                ['slug' => 'khwe', 'name' => 'Khwe', 'claim' => 'autonomy', 'description' => 'Call for autonomy for the Khwe people of Namibia\'s Bwabwata National Park area.'],
            ],
        ],
        'niger' => [
            'name' => 'Niger',
            'movements' => [
                ['slug' => 'agadez', 'name' => 'Agadez', 'claim' => 'independence', 'description' => 'Call for the independence of Niger\'s Agadez Region, home to many Tuareg people.'],
            ],
        ],
        'nigeria' => [
            'name' => 'Nigeria',
            'movements' => [
                ['slug' => 'biafra', 'name' => 'Biafra', 'claim' => 'self-determination', 'description' => 'Call for a Republic of Biafra, as a state or autonomous area, in south-eastern Nigeria, linked to Igbo people.'],
                ['slug' => 'oduduwa', 'name' => 'Oduduwa', 'claim' => 'self-determination', 'description' => 'Call for a Republic of Oduduwa, as a state or autonomous area, for Yoruba people in south-western Nigeria.'],
                ['slug' => 'niger-delta', 'name' => 'Niger Delta', 'claim' => 'self-determination', 'description' => 'Self-determination claims in Nigeria\'s Niger Delta; a Niger Delta Republic declared by Isaac Adaka Boro in the 1960s was never established.'],
                ['slug' => 'arewa', 'name' => 'Arewa', 'claim' => 'self-determination', 'description' => 'Proposal for an Arewa Republic, as a state or autonomous area, in northern Nigeria, linked to Hausa and Kanuri people.'],
                ['slug' => 'ogoniland', 'name' => 'Ogoniland', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous Ogoniland in Nigeria\'s Rivers State, home to Ogoni people.'],
                ['slug' => 'benin-kingdom', 'name' => 'Benin Kingdom', 'claim' => 'independence', 'description' => 'Proposal to re-establish the historic Kingdom of Benin as a state, linked to Edo and neighbouring peoples.'],
                ['slug' => 'middle-belt', 'name' => 'Middle Belt', 'claim' => 'autonomy', 'description' => 'Call for autonomy for Nigeria\'s Middle Belt, home to many ethnic groups.'],
                ['slug' => 'southern-kaduna', 'name' => 'Southern Kaduna', 'claim' => 'autonomy', 'description' => 'Call for a separate Southern Kaduna state within Nigeria\'s federation, linked on the list to Adara people.'],
                ['slug' => 'takuruku', 'name' => 'Takuruku', 'claim' => 'independence', 'description' => 'Proposal for a Republic of Takuruku in Nigeria\'s Benue State, linked to Tiv people.'],
                ['slug' => 'adamawa', 'name' => 'Adamawa', 'claim' => 'unclear', 'description' => 'Entry for Adamawa State in north-eastern Nigeria, linked to Mumuye and other peoples; the cited list names Adamawa as a proposed state but gives no further detail.'],
                ['slug' => 'efik', 'name' => 'Efik', 'claim' => 'independence', 'description' => 'Call for independence for the Efik people of Nigeria\'s Cross River State.'],
            ],
        ],
        'sao-tome-and-principe' => [
            'name' => 'São Tomé and Príncipe',
            'movements' => [
                ['slug' => 'principe', 'name' => 'Príncipe', 'claim' => 'autonomy', 'description' => 'Call for greater autonomy for the island of Príncipe in São Tomé and Príncipe.'],
            ],
        ],
        'senegal' => [
            'name' => 'Senegal',
            'movements' => [
                ['slug' => 'casamance', 'name' => 'Casamance', 'claim' => 'independence', 'description' => 'Claim for an independent Republic of Casamance in southern Senegal, home to many Diola people.'],
                ['slug' => 'touba', 'name' => 'Touba', 'claim' => 'autonomy', 'description' => 'Call for autonomy for the holy city of Touba in Senegal, centre of the Mouride Sufi brotherhood.'],
            ],
        ],
        'somalia' => [
            'name' => 'Somalia',
            'movements' => [
                ['slug' => 'somaliland', 'name' => 'Somaliland', 'claim' => 'independence', 'description' => 'Somaliland, in north-western Somalia, declared independence in 1991 and runs its own government; its independence is not widely recognised by other states.'],
            ],
        ],
        'south-africa' => [
            'name' => 'South Africa',
            'movements' => [
                ['slug' => 'cape-republic', 'name' => 'Cape Republic', 'claim' => 'self-determination', 'description' => 'Proposal for an independent or autonomous Cape Republic based on South Africa\'s Western Cape.'],
                ['slug' => 'sovereign-state-of-good-hope', 'name' => 'Sovereign State of Good Hope', 'claim' => 'self-determination', 'description' => 'Proposal for a Sovereign State of Good Hope, a state or autonomous area, for Khoisan, Griqua, Coloured and Cape Malay people.'],
                ['slug' => 'venda', 'name' => 'Venda', 'claim' => 'independence', 'description' => 'Proposal to restore Venda, a former homeland in Limpopo province, as a state for Venda people.'],
                ['slug' => 'volkstaat', 'name' => 'Volkstaat', 'claim' => 'self-determination', 'description' => 'Proposal for a Volkstaat, an Afrikaner homeland as a state or autonomous area within or outside South Africa.'],
                ['slug' => 'orange-free-state', 'name' => 'Orange Free State', 'claim' => 'independence', 'description' => 'Proposal to restore the Orange Free State, a 19th-century Boer republic, as a state in today\'s Free State province.'],
                ['slug' => 'zululand', 'name' => 'Zululand', 'claim' => 'independence', 'description' => 'Proposal for a Zululand state in South Africa\'s KwaZulu-Natal province, home to Zulu people.'],
            ],
        ],
        'south-sudan' => [
            'name' => 'South Sudan',
            'movements' => [
                ['slug' => 'rol-naath', 'name' => 'Rol Naath', 'claim' => 'independence', 'description' => 'Proposal for a Rol Naath state for Nuer people in South Sudan.'],
                ['slug' => 'azande', 'name' => 'Azande', 'claim' => 'independence', 'description' => 'Call for independence for the Azande people of South Sudan\'s Western Equatoria.'],
                ['slug' => 'abyei', 'name' => 'Abyei', 'claim' => 'autonomy', 'description' => 'Call for self-rule for the Abyei area, which is claimed by both Sudan and South Sudan and home to Dinka people.'],
                ['slug' => 'equatoria-lado', 'name' => 'Equatoria (Lado)', 'claim' => 'independence', 'description' => 'Proposal for a state called Equatoria or Lado in southern South Sudan, linked to Azande and other peoples.'],
            ],
        ],
        'sudan' => [
            'name' => 'Sudan',
            'movements' => [
                ['slug' => 'darfur', 'name' => 'Darfur', 'claim' => 'autonomy', 'description' => 'Proposal for an autonomous Darfur in western Sudan, or its union with Chad.'],
                ['slug' => 'beja-state', 'name' => 'Beja State', 'claim' => 'self-determination', 'description' => 'Proposal for a Beja state, independent or autonomous, in eastern Sudan, home to Beja people.'],
                ['slug' => 'abyei', 'name' => 'Abyei', 'claim' => 'autonomy', 'description' => 'Call for self-rule for the Abyei area, which is claimed by both Sudan and South Sudan and home to Dinka people.'],
                ['slug' => 'river-and-sea-state', 'name' => 'River and Sea State', 'claim' => 'independence', 'description' => 'Proposal for an independent \'River and Sea\' state in Sudan\'s Northern and River Nile states; alternatives listed are a Kush/Nubia state or union with Egypt.'],
                ['slug' => 'kush-nubia', 'name' => 'Kush/Nubia', 'claim' => 'independence', 'description' => 'Proposal for a Kush or Nubia state, named after ancient Nubian kingdoms, in Sudan\'s Northern and River Nile states; listed as an alternative to a River and Sea state.'],
                ['slug' => 'kauda', 'name' => 'Kauda', 'claim' => 'independence', 'description' => 'Proposal for a Democratic Republic of Kauda in Sudan\'s South Kordofan, home to Nuba people.'],
                ['slug' => 'gezira', 'name' => 'Gezira', 'claim' => 'autonomy', 'description' => 'Call for self-rule for Sudan\'s Gezira State, south of Khartoum.'],
                ['slug' => 'blue-nile', 'name' => 'Blue Nile', 'claim' => 'autonomy', 'description' => 'Call for autonomy for Sudan\'s Blue Nile State, linked on the list to Ingessana people.'],
                ['slug' => 'kordofan', 'name' => 'Kordofan', 'claim' => 'independence', 'description' => 'Proposal for a Kordofan state in central Sudan, home to Arab and Nuba peoples.'],
            ],
        ],
        'tanzania' => [
            'name' => 'Tanzania',
            'movements' => [
                ['slug' => 'zanzibar', 'name' => 'Zanzibar', 'claim' => 'independence', 'description' => 'Proposal for an independent Zanzibar, the semi-autonomous island region of Tanzania.'],
                ['slug' => 'mtwara', 'name' => 'Mtwara', 'claim' => 'independence', 'description' => 'Proposal for a Mtwara state in south-eastern Tanzania\'s Mtwara Region, home to Makonde people.'],
                ['slug' => 'pemba', 'name' => 'Pemba', 'claim' => 'independence', 'description' => 'Proposal for a Pemba Island state, part of Zanzibar in Tanzania, linked to Shirazi people.'],
            ],
        ],
        'togo' => [
            'name' => 'Togo',
            'movements' => [
                ['slug' => 'est-mono', 'name' => 'Est-Mono', 'claim' => 'independence', 'description' => 'Call for the independence of Togo\'s Est-Mono Prefecture, linked on the list to Kabye people.'],
            ],
        ],
        'tunisia' => [
            'name' => 'Tunisia',
            'movements' => [
                ['slug' => 'djerba', 'name' => 'Djerba', 'claim' => 'self-determination', 'description' => 'Proposal for Djerba island, home to Jerba Berber speakers, as an autonomous area or state of its own.'],
            ],
        ],
        'uganda' => [
            'name' => 'Uganda',
            'movements' => [
                ['slug' => 'acholi', 'name' => 'Acholi', 'claim' => 'autonomy', 'description' => 'Call for autonomy within Uganda for the Acholi people of northern Uganda.'],
                ['slug' => 'buganda', 'name' => 'Buganda', 'claim' => 'autonomy', 'description' => 'Call for greater autonomy for the Buganda kingdom in central Uganda, home to Baganda people.'],
                ['slug' => 'rwenzururu', 'name' => 'Rwenzururu', 'claim' => 'autonomy', 'description' => 'Call for greater autonomy for Rwenzururu in western Uganda\'s Rwenzori area, home to Konjo people.'],
                ['slug' => 'ankole', 'name' => 'Ankole', 'claim' => 'autonomy', 'description' => 'Call to restore the Ankole kingdom in western Uganda, home to Nkole people.'],
                ['slug' => 'karamoja', 'name' => 'Karamoja', 'claim' => 'autonomy', 'description' => 'Call to raise Karamoja in north-eastern Uganda, home to Karamojong people, to the status of a region.'],
                ['slug' => 'tooro', 'name' => 'Tooro', 'claim' => 'autonomy', 'description' => 'Call to raise the Tooro Kingdom in western Uganda to the status of a region.'],
            ],
        ],
        'zambia' => [
            'name' => 'Zambia',
            'movements' => [
                ['slug' => 'barotseland', 'name' => 'Barotseland', 'claim' => 'independence', 'description' => 'Claim for an independent Barotseland in western Zambia, home to Barotse (Lozi) people.'],
                ['slug' => 'southern-province', 'name' => 'Southern Province', 'claim' => 'independence', 'description' => 'Proposal for a separate state formed from Zambia\'s Southern Province, home to Tonga people.'],
            ],
        ],
        'zimbabwe' => [
            'name' => 'Zimbabwe',
            'movements' => [
                ['slug' => 'mthwakazi', 'name' => 'Mthwakazi (Matabeleland)', 'claim' => 'independence', 'description' => 'Proposal for an independent Mthwakazi state in Zimbabwe\'s Matabeleland, home to Ndebele people.'],
                ['slug' => 'manicaland', 'name' => 'Manicaland', 'claim' => 'autonomy', 'description' => 'Call for autonomy for Manicaland Province in eastern Zimbabwe, home to Shona people.'],
            ],
        ],
        'france' => [
            'name' => 'France',
            'movements' => [
                ['slug' => 'reunion', 'name' => 'Réunion', 'claim' => 'independence', 'description' => 'Proposal for an independent Republic of Réunion, a French overseas department in the Indian Ocean.'],
                ['slug' => 'mayotte', 'name' => 'Mayotte', 'claim' => 'unclear', 'description' => 'The cited list notes autonomist and separatist currents in Mayotte, which became a French department in 2011 after a vote. It names no organisation.'],
            ],
        ],
        'portugal' => [
            'name' => 'Portugal',
            'movements' => [
                ['slug' => 'madeira', 'name' => 'Madeira', 'claim' => 'autonomy', 'description' => 'Call for greater autonomy for Madeira, a Portuguese autonomous region in the Atlantic off north-west Africa.'],
            ],
        ],
        'spain' => [
            'name' => 'Spain',
            'movements' => [
                ['slug' => 'canary-islands', 'name' => 'Canary Islands', 'claim' => 'independence', 'description' => 'Proposal for an independent Republic of the Canary Islands, a Spanish autonomous community off north-west Africa.'],
            ],
        ],
        'united-kingdom' => [
            'name' => 'United Kingdom',
            'movements' => [
                ['slug' => 'chagos-archipelago', 'name' => 'Chagos Archipelago', 'claim' => 'sovereignty dispute', 'description' => 'Chagossian claims for a Chagos Archipelago state or for union with Mauritius; sovereignty over the islands has been disputed between Britain and Mauritius.'],
            ],
        ],
        'yemen' => [
            'name' => 'Yemen',
            'movements' => [
                ['slug' => 'socotra', 'name' => 'Socotra', 'claim' => 'autonomy', 'description' => 'Call for autonomy for Yemen\'s Socotra archipelago, home to Soqotri people.'],
            ],
        ],
        'western-sahara' => [
            'name' => 'Western Sahara',
            'movements' => [
                ['slug' => 'sahrawi-arab-democratic-republic', 'name' => 'Sahrawi Arab Democratic Republic', 'claim' => 'independence', 'description' => 'State proclaimed in 1976, claiming all of Western Sahara and recognised by some countries; it controls the eastern part and Morocco administers the rest. A member of the African Union.'],
            ],
        ],
    ],

];
