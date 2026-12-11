---
description: Newsroom stage 2 (revise). Fix packages the server's check refused, once. Writes only to run/<date>/work/.
argument-hint: YYYY-MM-DD
---

# Revision stage for $ARGUMENTS

The runner sent every package in `run/$ARGUMENTS/work/` to the server's check. The answers are in `run/$ARGUMENTS/checks/check-<id>.json` (`ok`, `reasons`, `gates`).

For each check with `"ok": false`, use a `reporter` agent (at most 4 at a time) and give it the package id and the reasons. The reporter fixes `work/pkg-<id>.json` so that every reason is resolved **by improving the reporting**, never by removing the evidence that a rule asks for or by weakening the story's accuracy. If a reason cannot be fixed honestly (for example only one independent source exists, or an excerpt cannot be found on the page), the reporter deletes nothing but writes `work/dropped-<id>.json` with the reason; the runner then leaves that story out.

Packages with `"ok": true` are not touched. Do not create new stories in this stage. Follow `untrusted-content` at all times.
