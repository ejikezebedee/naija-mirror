---
description: Newsroom stage 4 (corrections). Re-check the desk's AI stories from the last 7 days and propose corrections, updates or a retraction. Writes only to run/<date>/corrections/.
argument-hint: YYYY-MM-DD
---

# Corrections stage for $ARGUMENTS

Use the `corrections-monitor` agent with the list in `run/$ARGUMENTS/runner/recent-ai-stories.json` (only stories with `"ai_generated": true` and a `url`). It writes `run/$ARGUMENTS/corrections/corr-<story id>.json` for each story that needs action.

These are proposals only. The runner freezes each one, and a separate checking process (`check-correction`) opens the story and every cited source before anything is filed; a proposal it cannot confirm is not filed. The runner then files at most 5 corrections per day, counting every run of that day, only for those stories. Every checked retraction is sent: it takes the story down and pauses the desk; the website adds at most 1 retraction note a day, and past that the story still goes down without its note. Follow `untrusted-content` at all times.
