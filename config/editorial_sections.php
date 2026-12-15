<?php

/*
 * Editorial sections (register item ENG-07; App\Support\EditorialSections, /sections/<slug>).
 *
 * Each editorial section is a standing page that draws its stories by rule from what the newsroom already publishes,
 * the same way the coverage hubs do (config/hubs.php, App\Support\Hubs): a story belongs to a section when it matches
 * ANY of the section's rules, and inside one rule every condition must hold:
 *   sections  the story is filed in one of these sections (category slugs; a section's sub-sections are NOT implied)
 *   topics    the story carries one of these topics (tag slugs)
 *   kinds     the story is one of these kinds (App\Enums\ArticleKind values)
 * Sponsored stories and podcast episodes are never listed: these are pages of the newsroom's own journalism.
 *
 * A section OPENS only when it has EditorialSections::OPEN_AT published stories. Until then it is not in the header,
 * the front page or the sitemap, and its page tells readers the first stories are being prepared and is noindex, so
 * an empty or thin section is never an indexable page (the noindex-when-empty rule of the SEO release, PR #65).
 *
 * Only real sections, topics and kinds are named; a slug that does not exist matches nothing. The intro says what the
 * section covers and how it is built; it states no facts about events, so it cannot go out of date or invent anything.
 * "The Unreported World" draws only on the topic `unreported-world`, which a person adds to a story: whether a story was
 * under-reported is an editorial judgement, so no rule guesses it.
 *
 * A section's slug must not be the slug of a section in the database: /sections/<slug> shows the database section first.
 * The order below is the order of the front page, the header menu and the /sections page.
 */

return [

    'beyond-the-headlines' => [
        'title' => 'Beyond the Headlines',
        'description' => 'Analysis and explainers from The Naija Mirror: the background, context and evidence behind the news.',
        'intro' => 'Our analysis and explainers from every desk, newest first. Analysis is our journalists\' interpretation of the reporting and the sources it cites; explainers give the background to a subject in the news.',
        'rules' => [
            ['kinds' => ['analysis', 'explainer']],
        ],
    ],

    'global-watch' => [
        'title' => 'Global Watch',
        'description' => 'International news and analysis from The Naija Mirror: world affairs, geopolitics and politics beyond Nigeria.',
        'intro' => 'Our reporting on world affairs: the World, Asia and Americas desks together with our international, European and geopolitical coverage.',
        'rules' => [
            ['sections' => ['world', 'asia', 'americas', 'international-politics', 'european-politics', 'geopolitics']],
        ],
    ],

    'the-unreported-world' => [
        'title' => 'The Unreported World',
        'description' => 'Stories from places and communities that receive little international attention, reported by The Naija Mirror.',
        'intro' => 'Developments that matter to the communities they affect but receive little attention elsewhere. An editor adds a story here after comparing its coverage; we do not call a story suppressed or exclusive without evidence.',
        'rules' => [
            ['topics' => ['unreported-world']],
        ],
    ],

    'africa-unfiltered' => [
        'title' => 'Africa Unfiltered',
        'description' => 'News and analysis from across Africa by The Naija Mirror: politics, economies and societies on the continent.',
        'intro' => 'Our reporting from across the continent: the Africa desk together with our African politics coverage, with the source of every story shown.',
        'rules' => [
            ['sections' => ['africa', 'african-politics']],
        ],
    ],

    'global-investigations' => [
        'title' => 'Global Investigations',
        'description' => 'Investigations by The Naija Mirror: reporting that follows the documents, the money and the decisions.',
        'intro' => 'Our investigative reporting, from Nigeria and beyond. Every investigation names its sources and documents as far as is safe, and says plainly what is established and what is alleged.',
        'rules' => [
            ['sections' => ['investigations']],
            ['topics' => ['investigation', 'investigations']],
        ],
    ],

    'power-and-accountability' => [
        'title' => 'Power & Accountability',
        'description' => 'Reporting on how power is used: governance, public policy, public spending and fact checks by The Naija Mirror.',
        'intro' => 'Our reporting on governments and public institutions: governance, public policy, accountability and fact checks of public claims, checked against official records where they exist.',
        'rules' => [
            ['sections' => ['accountability', 'governance', 'public-policy', 'fact-check']],
            ['kinds' => ['fact-check']],
        ],
    ],

    'heritage-and-identity' => [
        'title' => 'Heritage & Identity',
        'description' => 'Culture, heritage, history and identity, from Igbo culture and the diaspora to the wider world, by The Naija Mirror.',
        'intro' => 'Our reporting on culture and heritage: languages, festivals, history, the arts and the lives of communities at home and in the diaspora.',
        'rules' => [
            ['sections' => ['culture', 'igbo-culture', 'igbo-heritage', 'igbo-diaspora']],
            ['topics' => ['heritage', 'igbo-culture', 'igbo-heritage', 'igbo-diaspora']],
        ],
    ],

    'science-and-innovation' => [
        'title' => 'Science & Innovation',
        'description' => 'Science, research and technology news and explainers from The Naija Mirror.',
        'intro' => 'Our science and technology reporting: research, discoveries and the technologies changing how people live and work.',
        'rules' => [
            ['sections' => ['science', 'technology']],
        ],
    ],

];
