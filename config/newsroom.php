<?php

return [
    // Staff must enrol a TOTP authenticator before using the newsroom. Disable only for local development.
    'require_mfa' => (bool) env('NEWSROOM_REQUIRE_MFA', true),

    // Publication needs an approval from someone other than the article's author.
    'independent_approval' => (bool) env('NEWSROOM_INDEPENDENT_APPROVAL', true),

    // When true, content edits to an already-public article also need a fresh approval.
    // Default false so editors can correct live copy quickly; every edit is still revisioned and audited.
    'approval_for_published_edits' => (bool) env('NEWSROOM_APPROVAL_FOR_PUBLISHED_EDITS', false),

    'invitation_hours' => (int) env('NEWSROOM_INVITATION_HOURS', 72),

    // Login throttling per email + IP.
    'login_max_attempts' => 5,
    'login_decay_seconds' => 900,
];
