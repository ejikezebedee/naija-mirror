<?php

/*
 * The Igbo News section (owner's request of 2026-12-12, docs/newsroom/IGBO-DESK.md): a top-level section with six
 * sub-sections. The categories are created by the migration 2026_12_12_000300_igbo_section (a test keeps the two in
 * step). The newsroom plugin's Igbo beat (newsroom-plugin/skills/source-intelligence/references/igbo-beat.json) uses
 * the same slugs.
 *
 * Cross-listing: a story filed in another section (for example Politics) also appears on an Igbo page when it carries
 * the topic whose slug is that page's slug: "Igbo" (igbo) for the whole section, "Igbo politics" (igbo-politics) and so
 * on for a sub-section (App\Support\IgboSection). Editors type the topic name in the article form; the automated desk
 * sends the slugs in a package's `also_in`.
 */

return [

    'section' => 'igbo',

    'name' => 'Igbo News',

    'description' => 'News about Ndigbo at home and abroad: Igbo politics and Ohanaeze, the courts, heritage, culture and festivals, the five South-East states and the diaspora.',

    // The topic that cross-lists a story on the whole section ("Igbo" slugs to igbo).
    'topic' => 'Igbo',

    // Sub-section slug => name shown on the site, the topic that cross-lists a story there (its slug is the
    // sub-section's slug) and a one-line description. Order = order in the menu and the filter.
    'subsections' => [
        'igbo-politics' => [
            'name' => 'Ohanaeze & Igbo politics',
            'topic' => 'Igbo politics',
            'description' => 'Ohanaeze Ndigbo, Igbo political leaders and the South-East in national politics.',
        ],
        'igbo-courts' => [
            'name' => 'Courts & justice',
            'topic' => 'Igbo courts',
            'description' => 'Court cases and justice in and about the South-East, reported from court records and reliable outlets.',
        ],
        'igbo-heritage' => [
            'name' => 'Heritage & history',
            'topic' => 'Igbo heritage',
            'description' => 'News about Igbo heritage and history: Igbo-Ukwu, the Nri Kingdom, Lejja and new research.',
        ],
        'igbo-culture' => [
            'name' => 'Culture & festivals',
            'topic' => 'Igbo culture',
            'description' => 'Igbo language, arts and festivals such as the New Yam festival and Ofala.',
        ],
        'south-east' => [
            'name' => 'South-East states',
            'topic' => 'South-East',
            'description' => 'News from Anambra, Enugu, Imo, Abia and Ebonyi states.',
        ],
        'igbo-diaspora' => [
            'name' => 'Diaspora',
            'topic' => 'Igbo diaspora',
            'description' => 'Ndigbo in other Nigerian states and abroad.',
        ],
    ],

];
