---
description: Newsroom stage 4 (corrections). Re-check the desk's AI stories from the last 7 days and propose corrections, updates or a retraction. Writes only to run/<date>/corrections/.
argument-hint: YYYY-MM-DD
---

# Corrections stage for $ARGUMENTS

Use the `corrections-monitor` agent with the list in `run/$ARGUMENTS/runner/recent-ai-stories.json` (only stories with `"ai_generated": true` and a `url`). It writes `run/$ARGUMENTS/corrections/corr-<story id>.json` for each story that needs action. The runner files at most 5 corrections and 1 retraction per day, only for those stories. Follow `untrusted-content` at all times.
