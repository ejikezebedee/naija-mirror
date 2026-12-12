<?php

/*
 * The header "Sections" menu (owner's request of 2026-12-12: "create sub-menu and arrange those menu that is getting
 * too long"). The one source for the menu: App\Support\Navigation builds the header menu, the phone menu and the
 * /sections page from this list and the sections in the database. The footer stays flat.
 *
 * Each top-level entry is a link (`route`, or `section` = a category slug) or a group with `items`. A group's own link
 * is where its name goes without JavaScript (the first useful page for it; `sections` means its place on the
 * /sections page). An item is a `section` (category slug; skipped while it does not exist), a `country` (slug of
 * config/coverage.php), or `children` => a category slug, which adds that section's sub-sections from the database.
 *
 * No page may lose its menu entry: every top-level section that is not named here is added to the last group
 * ("More"), so a section an editor creates later still appears.
 */

return [

    'top' => [
        ['label' => 'Home', 'route' => 'home'],
        ['label' => 'Politics', 'section' => 'politics'],
        [
            'key' => 'igbo',
            'label' => 'Igbo News',
            'link' => ['section' => 'igbo'],
            'items' => [
                ['section' => 'igbo', 'label' => 'All Igbo News'],
                ['children' => 'igbo'],
            ],
        ],
        [
            'key' => 'nigeria-africa',
            'label' => 'Nigeria & Africa',
            'link' => ['sections' => true],
            'items' => [
                ['country' => 'nigeria'],
                ['section' => 'africa'],
                ['section' => 'autonomist-movements'],
            ],
        ],
        [
            'key' => 'world',
            'label' => 'World',
            'link' => ['section' => 'world'],
            'items' => [
                ['section' => 'world', 'label' => 'All World'],
                ['children' => 'world'],
            ],
        ],
        [
            'key' => 'business-tech',
            'label' => 'Business & Tech',
            'link' => ['sections' => true],
            'items' => [
                ['section' => 'business'],
                ['section' => 'technology'],
                ['section' => 'science'],
            ],
        ],
        [
            'key' => 'life',
            'label' => 'Life',
            'link' => ['sections' => true],
            'items' => [
                ['section' => 'education'],
                ['section' => 'health'],
                ['section' => 'culture'],
                ['section' => 'entertainment'],
                ['section' => 'sports'],
            ],
        ],
        ['label' => 'Opinion', 'section' => 'opinion'],
        [
            'key' => 'more',
            'label' => 'More',
            'link' => ['sections' => true],
            'items' => [
                ['section' => 'podcast'],
                ['section' => 'accountability'],
            ],
        ],
    ],

];
