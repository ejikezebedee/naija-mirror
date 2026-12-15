<?php

/*
 * The header navigation in two rows (owner's request of 2026-12-12: "Take a look how news platform is been
 * structured please follow the method"; it replaces the drop-down menu of the same day). The one source for the
 * header, the footer's section row and the /sections page: App\Support\Navigation builds them from this list and the
 * sections in the database.
 *
 * Row 1 lists the main sections, in this order. Row 2 shows the `sub` links of the section the reader is in (on the
 * front page, the news regions). Each entry links to a `route`, a `section` (category slug), a `country` (slug of
 * config/coverage.php) or an `editorial` section (slug of config/editorial_sections.php, shown only once it has
 * opened); an entry whose target does not exist is left out. A `section` entry also shows that
 * section's own sub-sections from the database in row 2, after its `sub` links.
 *
 * No page may lose its place: every top-level section that is not named here is added to the row 2 of the last entry
 * ("More"), so a section an editor creates later still appears (in the header on /sections, and on the /sections page).
 */

return [

    'rows' => [
        [
            'key' => 'home',
            'label' => 'Home',
            'route' => 'home',
            'sub' => [
                ['country' => 'nigeria'],
                ['section' => 'africa'],
                ['section' => 'asia'],
                ['section' => 'americas'],
                ['section' => 'autonomist-movements'],
                ['section' => 'accountability'],
            ],
        ],
        ['key' => 'politics', 'label' => 'Politics', 'section' => 'politics', 'sub' => [['route' => 'politics.data', 'label' => 'Political database']]],
        ['key' => 'igbo', 'label' => 'Igbo News', 'section' => 'igbo'],
        [
            'key' => 'nigeria',
            'label' => 'Nigeria',
            'country' => 'nigeria',
            // Not Autonomist Movements: it covers movements across Africa, so its pages belong to the Africa entry
            // (Navigation::current() picks the first entry whose sub-links hold the page's section).
            'sub' => [['section' => 'igbo'], ['section' => 'accountability']],
        ],
        ['key' => 'africa', 'label' => 'Africa', 'section' => 'africa', 'sub' => [['country' => 'nigeria'], ['section' => 'autonomist-movements']]],
        ['key' => 'world', 'label' => 'World', 'section' => 'world'],
        ['key' => 'business', 'label' => 'Business', 'section' => 'business'],
        ['key' => 'technology', 'label' => 'Technology', 'section' => 'technology', 'sub' => [['section' => 'science']]],
        ['key' => 'health', 'label' => 'Health', 'section' => 'health', 'sub' => [['section' => 'education']]],
        ['key' => 'culture', 'label' => 'Culture', 'section' => 'culture', 'sub' => [['section' => 'entertainment']]],
        ['key' => 'sport', 'label' => 'Sport', 'section' => 'sports'],
        ['key' => 'opinion', 'label' => 'Opinion', 'section' => 'opinion'],
        [
            'key' => 'more',
            'label' => 'More',
            'route' => 'sections',
            'sub' => [
                ['section' => 'podcast'],
                ['section' => 'accountability'],
                ['section' => 'science'],
                ['section' => 'education'],
                ['section' => 'entertainment'],
                // Editorial sections (config/editorial_sections.php): each appears here only once it has opened.
                ['editorial' => 'beyond-the-headlines'],
                ['editorial' => 'global-watch'],
                ['editorial' => 'the-unreported-world'],
                ['editorial' => 'africa-unfiltered'],
                ['editorial' => 'global-investigations'],
                ['editorial' => 'power-and-accountability'],
                ['editorial' => 'heritage-and-identity'],
                ['editorial' => 'science-and-innovation'],
            ],
        ],
    ],

];
