<?php

/*
 * Durable coverage hubs (audit brief of 2026-12-13, item 11; App\Support\Hubs, /hubs/<slug>).
 *
 * Each hub is one persistent page with a plain-language introduction, the desk that keeps it, and a story list that
 * stays fresh on its own: the newest published stories that match the hub's rules, with no hand-picking needed.
 * A story matches a hub when it matches ANY of the hub's rules. Inside one rule every condition must hold:
 *   sections  the story is filed in one of these sections (category slugs; a section's sub-sections are NOT implied)
 *   topics    the story carries one of these topics (tag slugs)
 *   kinds     the story is one of these kinds (App\Enums\ArticleKind values)
 * `trackers` (hub of the accountability desk only) lists the states whose verified tracker records the page shows;
 * stories linked to those records in the newsroom screens also match.
 *
 * Only real, existing sections and topics are used; a slug that does not exist simply matches nothing. Desks are the
 * collective newsroom desks (no named individuals). The intro text describes what the page covers and how; it states
 * no facts about events, so it cannot go out of date or invent anything.
 */

$southEastTopics = ['south-east', 'imo', 'imo-state', 'abia', 'abia-state', 'anambra', 'anambra-state', 'ebonyi', 'ebonyi-state', 'enugu', 'enugu-state'];

return [

    'imo-south-east-promises' => [
        'title' => 'Imo and the South East: promises versus delivery',
        'kicker' => 'Accountability',
        'parent' => ['name' => 'Accountability', 'route' => 'accountability'],
        'description' => 'What governments in Imo, Abia, Anambra, Ebonyi and Enugu promised, what the official records show, and what our reporters found.',
        'intro' => [
            'This page follows public promises in Imo State and the rest of the South East, Abia, Anambra, Ebonyi and Enugu, and checks them against what was delivered: roads, schools, hospitals, water and other public works.',
            'Every project in the tracker below comes from an official document we hold, such as a budget, a contract award or a government statement. We show an amount only when that document states it, and we say plainly when something is not yet verified.',
        ],
        'desk' => 'Accountability and South-East desk',
        'rules' => [
            ['sections' => ['accountability', 'governance', 'public-policy', 'investigations', 'fact-check', 'nigeria'], 'topics' => $southEastTopics],
            ['sections' => ['south-east'], 'kinds' => ['analysis', 'explainer', 'fact-check']],
        ],
        'trackers' => ['Imo', 'Abia', 'Anambra', 'Ebonyi', 'Enugu'],
        'more' => [
            ['label' => 'South-East states', 'section' => 'south-east'],
            ['label' => 'Public project tracker', 'route' => 'accountability.projects'],
            ['label' => 'Promise tracker', 'route' => 'accountability.promises'],
            ['label' => 'Report a problem with a public project', 'route' => 'accountability.report'],
        ],
        'empty' => 'Our first reports for this page are being prepared. Each one will be checked against official records before it appears here.',
    ],

    'igbo-culture-diaspora' => [
        'title' => 'Igbo culture and the diaspora',
        'kicker' => 'Igbo News',
        'parent' => ['name' => 'Igbo News', 'section' => 'igbo'],
        'description' => 'Igbo language, festivals, arts and heritage, and the lives of Ndigbo in other Nigerian states and abroad, reported by The Naija Mirror.',
        'intro' => [
            'This page brings together our reporting on Igbo culture and heritage, such as language, festivals, food, arts and history, and on Ndigbo living in other parts of Nigeria and around the world.',
            'We aim for specific reporting: named places, events and people speaking for themselves, with the source of every story shown. Tell us about an event, a community or a person we should cover.',
        ],
        'desk' => 'Igbo News desk',
        'rules' => [
            ['sections' => ['igbo-culture', 'igbo-heritage', 'igbo-diaspora']],
            ['topics' => ['igbo-culture', 'igbo-heritage', 'igbo-diaspora']],
        ],
        'more' => [
            ['label' => 'Culture & festivals', 'section' => 'igbo-culture'],
            ['label' => 'Heritage & history', 'section' => 'igbo-heritage'],
            ['label' => 'Diaspora', 'section' => 'igbo-diaspora'],
            ['label' => 'All Igbo News', 'section' => 'igbo'],
        ],
        'empty' => 'Our first stories for this page are being prepared. Coverage of Igbo culture and the diaspora will appear here as it is published.',
    ],

    'nigeria-elections-explained' => [
        'title' => 'Nigeria elections and public services, explained',
        'kicker' => 'Politics',
        'parent' => ['name' => 'Politics', 'route' => 'politics'],
        'description' => 'Plain explanations of how elections and public services work in Nigeria, with our election reporting and verified records from official sources.',
        'intro' => [
            'This page explains how elections and public services work in Nigeria: who runs them, what the rules are and how citizens can take part, together with our latest election reporting.',
            'We publish explainers only after checking the official information behind them. We do not fill in dates, deadlines or results that the responsible body has not published; where something is not yet confirmed, we say so.',
        ],
        'desk' => 'Politics desk',
        'rules' => [
            ['sections' => ['elections']],
            ['sections' => ['nigeria', 'governance', 'public-policy', 'fact-check'], 'kinds' => ['explainer']],
        ],
        'elections' => true,
        'more' => [
            ['label' => 'Elections', 'route' => 'politics.topic', 'params' => ['elections']],
            ['label' => 'Nigerian politics', 'route' => 'politics.topic', 'params' => ['nigeria']],
            ['label' => 'Political database', 'route' => 'politics.data'],
            ['label' => 'Fact check', 'route' => 'politics.topic', 'params' => ['fact-check']],
        ],
        'empty' => 'Our first explainers for this page are being prepared. Each one is checked against official information before it is published.',
    ],

];
