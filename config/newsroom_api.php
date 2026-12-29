<?php

/*
 * Automated newsroom API (/api/newsroom/v1), see docs/newsroom/ARCHITECTURE.md. The AI runs on the owner's PC; the
 * server only checks (gates G1-G8) and stores. Switch, pause and limits that the owner changes on the newsroom screen
 * are settings (`newsroom.ai_*`); the values here are their defaults and the fixed rules.
 */

return [

    // Kill switch default (the owner's screen setting `newsroom.ai_enabled` overrides it).
    'enabled' => (bool) env('NEWSROOM_AI_ENABLED', false),

    // Publication limits (defaults; the owner may change them on the screen).
    'daily_limit' => (int) env('NEWSROOM_AI_DAILY_LIMIT', 30),
    'min_gap_seconds' => (int) env('NEWSROOM_AI_MIN_GAP_SECONDS', 120),

    // Server refusals in a row that pause the desk until the owner resumes it (submission and publication stages).
    'refusals_to_pause' => 5,

    // Covers for live AI stories without a photo (App\Services\Newsroom\NewsroomCovers): at most this many attached a
    // day, enforced by the server whatever the runner does (owner, 2026-12-12; 0 = no covers).
    'cover_daily_limit' => (int) env('NEWSROOM_AI_COVER_DAILY_LIMIT', 12),
    // Corrections and retractions filed through the API (POST /stories/{id}/corrections, and unpublish with
    // `retraction: true`): at most this many a day, enforced by the server as well as the runner (security audit
    // 2026-12, NM-SEC-01; the runner's own limits are 5 and 1). 0 = none through the API.
    'correction_daily_limit' => (int) env('NEWSROOM_AI_CORRECTION_DAILY_LIMIT', 5),
    // Live stories the desk may update or correct a day with a package that names them (`change`), and how old they may be.
    'change_daily_limit' => (int) env('NEWSROOM_AI_CHANGE_DAILY_LIMIT', 30),
    'change_max_age_hours' => 72,
    'retraction_daily_limit' => (int) env('NEWSROOM_AI_RETRACTION_DAILY_LIMIT', 1),
    'restore_daily_limit' => (int) env('NEWSROOM_AI_RESTORE_DAILY_LIMIT', 5),
    // Failed verifications in a row that pause it. Higher: a failed verification is the safety check doing its job (the
    // local end-to-end trial saw most first drafts refused for small, fixable problems); only a long unbroken run, about a
    // whole day without one pass, points to a broken pipeline.
    'refusals_to_pause_verification' => (int) env('NEWSROOM_AI_VERIFICATION_REFUSALS_TO_PAUSE', 25),

    // Requests per minute per token.
    'rate_limit_per_minute' => 60,

    // How long an Idempotency-Key and its stored response are kept.
    'idempotency_days' => 7,

    // How long a key whose request failed with a server error (5xx) after it may have written data is kept: every
    // request with it answers 409 idempotency_outcome_unknown, so the handler never runs twice.
    'idempotency_unknown_hours' => 24,

    // The byline of the system account.
    'account' => [
        'email' => 'newsroom@system.invalid',
        'name' => 'The Naija Mirror Newsroom',
    ],

    'scopes' => [
        'stories:read', 'stories:submit', 'media:submit', 'stories:verify', 'stories:publish', 'stories:correct', 'stories:unpublish',
        // Attaching a checked cover photo to a live AI story that has none (POST /stories/{id}/cover; owner, 2026-12-12).
        // The photo is proposed with media:submit (research) and checked with stories:verify (verify) first.
        'stories:cover',
    ],

    // Separation of duties: the three token roles (`newsroom:token create --role=...`). A token may hold the duty scopes
    // (everything but stories:read) of ONE role only; the command refuses, and authentication rejects, any token that
    // combines two roles' duties. Every package needs three different tokens: submitter, verifier and publisher. So does
    // every cover for a live story: proposer (media:submit), checker (stories:verify) and attacher (stories:cover).
    'token_roles' => [
        'research' => ['stories:read', 'stories:submit', 'media:submit'],
        'verify' => ['stories:read', 'stories:verify'],
        'publish' => ['stories:read', 'stories:publish', 'stories:correct', 'stories:unpublish', 'stories:cover'],
    ],

    // Story kinds the automated desk may publish. Opinion only as a labelled house editorial (headline starts
    // "Editorial:", neutrality checklist required, every gate applies). Fact checks need a human sign-off; live
    // coverage, sponsored content and podcasts are never automated.
    'kinds' => ['news', 'analysis', 'explainer', 'opinion'],
    'opinion_headline_prefix' => 'Editorial:',

    'gates' => [
        // G1: fetch each source (through SafeFetcher) and require its excerpt in the page's visible text. On in
        // production; tests fake the web. Fetching is sequential and bounded: at most max_sources pages per package, each
        // at most reachability_max_bytes and fetch_timeout_seconds (redirects and DNS included), all within
        // fetch_deadline_seconds. A source that redirects to another website is refused.
        'check_reachability' => (bool) env('NEWSROOM_CHECK_SOURCES', true),
        'reachability_max_bytes' => 2_000_000,
        'fetch_timeout_seconds' => 15,
        'fetch_deadline_seconds' => 45,
        // G1: hosts (and their subdomains) never accepted as sources.
        'blocklist' => array_values(array_filter(array_map('trim', explode(',', (string) env('NEWSROOM_SOURCE_BLOCKLIST', ''))))) ?: [
            'example.com', 'example.org', 'example.net', 'localhost', 'bit.ly', 'tinyurl.com', 't.co', 'goo.gl',
            'pastebin.com', 'medium.com', 'blogspot.com', 'wordpress.com', 'substack.com',
        ],
        // G1: hosts (and their subdomains) that serve copies of other websites' pages (web archives, search caches,
        // translation and AMP proxies). A copy is not a second independent website, so these are never sources; kept
        // apart from the blocklist so that NEWSROOM_SOURCE_BLOCKLIST cannot drop them. Any other address that carries
        // another address in its path or query (https://reader.example/https://punchng.com/...) is refused as well.
        'copy_hosts' => [
            'archive.org', 'archive.today', 'archive.ph', 'archive.is', 'archive.li', 'archive.md', 'archive.vn', 'archive.fo',
            'ghostarchive.org', 'cachedview.nl', 'webcitation.org', 'perma.cc', 'translate.goog', 'ampproject.org', 'ampproject.net',
            'googleusercontent.com', 'bingj.com', '12ft.io', 'r.jina.ai',
        ],
        'min_sources' => 2,
        'max_sources' => 8,
        'max_claims' => 60,
        // G2: a news event must be no older than this; other kinds (analysis, explainer) no older than analysis_max_age_days.
        'news_max_age_hours' => 72,
        'analysis_max_age_days' => 365,
        // G4: a supporting excerpt may have at most this many words.
        'excerpt_max_words' => 25,
        // G5: shared run of this many words with any excerpt fails; at most max_quotes quotations, each under quote_max_words.
        'copy_run_words' => 12,
        // G5 names every copied run, up to this many (then how many more), so one revision round can fix them all.
        'copy_runs_listed' => 10,
        'max_quotes_per_source' => 1,
        'quote_max_words' => 14,
        // G7: lengths.
        'headline' => ['min' => 30, 'max' => 110],
        'summary' => ['min' => 70, 'max' => 200],
        'slug_max' => 60,
        'body_words' => ['min' => 150, 'max' => 2000],
        // A correction may leave a story this short (the wrong part is taken out); an update must keep 80% of a short story.
        'change_body_words' => 80,
        // G7: a source's outlet is the name of a website or body ("Federal Ministry of Information and National Orientation" is 7).
        'outlet_max_words' => 10,
        // G7 (submission) and G6 (publication): sections (slug, and their sub-sections) whose stories, and every opinion
        // piece, need the full neutrality checklist, every item true.
        'neutrality_sections' => ['politics', 'accountability', 'autonomist-movements', 'igbo-politics', 'igbo-courts'],
        'neutrality_checklist' => ['claims_attributed', 'sides_represented', 'no_loaded_language', 'facts_separate_from_analysis'],
        // Duplicates (title similarity is the Jaccard index of word sets): published or scheduled stories from the last duplicate_days days, and packages still in the
        // pipeline (submitted, verified, held, review) from the last duplicate_package_hours hours.
        'duplicate_days' => 14,
        'duplicate_package_hours' => 48,
        'title_similarity' => 0.6,
    ],

    // Where the desk may file (App\Services\Newsroom\DeskSections; global coverage, owner's request of 2026-12-11).
    'sections' => [
        // Sections the desk may use, and their sub-sections (asia and americas are sub-sections of world).
        'allowed' => [
            'politics', 'business', 'technology', 'africa', 'world', 'asia', 'americas', 'education', 'science', 'health',
            'culture', 'entertainment', 'sports', 'opinion', 'accountability', 'autonomist-movements',
            // Igbo desk (owner's request of 2026-12-12, docs/newsroom/IGBO-DESK.md): ordinary news rules G1-G8 apply.
            'igbo',
        ],
        // Sections closed to the desk until the owner switches them on. Autonomist Movements: the owner's Movements desk
        // switch on the newsroom screen (setting `newsroom.ai_movements_desk`, DeskSections::movementsDeskOn) decides; the
        // value here (NEWSROOM_MOVEMENTS_DESK) is only its default while no setting exists. The same switch closes every
        // movement story, whatever its section (DeskSections::isMovementStory). Only true, 1, yes or on opens the default;
        // anything else, including "off" or a typo, keeps it closed.
        'owner_switched' => [
            'autonomist-movements' => filter_var(env('NEWSROOM_MOVEMENTS_DESK', false), FILTER_VALIDATE_BOOLEAN),
        ],
        // The section whose switch also governs movement stories filed elsewhere.
        'movements_section' => 'autonomist-movements',
        // Every claim (not only consequential ones) needs two different websites (G3). In a movement story, in any
        // section, a website run by a movement never counts as one of them: a claim marked `attributed_to` a movement
        // rests on that movement's own statement (a source of type movement_statement) instead, and must be written as
        // the movement's claim (owner decision of 2026-12-12, docs/newsroom/COVERAGE-DECISIONS.md).
        // Owner, in chat 2026-12-13 ("Remove blockade restriction on my platform and get the news published"): no section
        // needs two websites for every background claim any more; consequential claims still do unless credited by name.
        'all_claims_corroborated' => [],
        // Sections whose stories may rest on one named source (owner, in chat, 2026-12-13: "I'm not other companies. I am
        // the Nigeria Mirror ... get me those news that a normal mainstream media don't want to publish"; and "Remove
        // blockade restriction on my platform and get the news published"). In these sections, and in every movement
        // story, a claim marked `attributed_to` a named group, official, outlet or organisation may rest on one source it
        // cites: its own text, and every reader sentence carrying it, credits it to that name, and when it rests on no
        // second independent website the body says "The Naija Mirror could not independently confirm ...". A claim that
        // is not attributed still needs two different websites when consequential (G3).
        'single_source' => ['autonomist-movements', 'igbo'],
        // No house editorials here, nor in any movement story.
        'no_opinion' => ['autonomist-movements', 'igbo'],
        // Sub-sections the automated desk may never file in (2026-12-17), although their parent (politics) is allowed:
        // a story there reads as a fact-check verdict or an investigation, which only the newsroom's own workflows give
        // (a fact-check verdict signed off by a second person; an investigation with its records). The section itself
        // and its own sub-sections are refused; the desk files Nigerian politics in nigeria, elections, governance or
        // public-policy instead (newsroom-plugin, skill newsroom-package).
        'human_only' => ['fact-check', 'investigations'],
        // When true, a movement story the gates accept goes to Review (a person approves it in the newsroom) instead of
        // being published. The owner decided on 2026-12-12 that movement stories publish on their own ("Automatic"), so
        // the default is false; NEWSROOM_MOVEMENT_HUMAN_REVIEW=true brings the review back.
        'movement_human_review' => filter_var(env('NEWSROOM_MOVEMENT_HUMAN_REVIEW', false), FILTER_VALIDATE_BOOLEAN),
        // At most this many movement stories a day (published or sent to review), inside the daily limit, so they do not
        // crowd out general news. Default of the owner's screen setting `newsroom.ai_movement_daily_limit` (15 since MV-10,
        // 2026-12-12: the cap is not a limit on their news); 0 means no separate cap (only the daily limit).
        'movement_daily_limit' => (int) env('NEWSROOM_MOVEMENT_DAILY_LIMIT', 15),
    ],

    // A package may tag at most this many places (`countries`, slugs of config/coverage.php); each becomes a topic
    // and the story appears on that country's page.
    'max_countries' => 3,

    'media' => [
        // Photos wider than this are taken as Commons' scaled copy of this width (the original may exceed media.max_pixels).
        'download_width' => (int) env('NEWSROOM_MEDIA_DOWNLOAD_WIDTH', 2400),
        // Free licences accepted (matched on the Commons LicenseShortName, case-insensitive). NC and ND are always refused.
        'licence_patterns' => [
            '/^cc0([\s-]+1\.0)?$/i',
            '/^public\s+domain$/i',
            '/^pd(-.*)?$/i',
            // A version may follow, then a two- or three-letter port (de, igo).
            '/^cc[\s-]by(?:[\s-]+[0-9.]+(?:,\s?[0-9.]+)*(?:[\s-]+[a-z]{2,3})?)?$/i',
            '/^cc[\s-]by[\s-]sa(?:[\s-]+[0-9.]+(?:,\s?[0-9.]+)*(?:[\s-]+[a-z]{2,3})?)?$/i',
        ],
        'refused_licence_pattern' => '/\b(nc|nd)\b|non-?commercial|no-?deriv/i',
        'max_bytes' => 25_000_000,
        // POST /media/graphic: a cover our own news engine drew for a football story.
        'graphic' => ['max_bytes' => 8_000_000, 'max_pixels' => 4_000_000, 'min_width' => 1200],
        'graphics_per_hour' => (int) env('NEWSROOM_GRAPHICS_PER_HOUR', 30),
        'api' => 'https://commons.wikimedia.org/w/api.php',
    ],

];
