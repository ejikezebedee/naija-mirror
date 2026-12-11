---
description: Newsroom stage 3 (independent verification) for ONE package. Check it against its sources. Writes only to run/<date>/verify/<id>/ (or run/<date>/verify-r2/<id>/).
argument-hint: YYYY-MM-DD package-id [verify-r2]
---

# Verification of one package

The arguments are: `$ARGUMENTS`. The first word is the run date (YYYY-MM-DD), written <date> below; the second word is the package id, written <id> below; the third word, if there is one, is the verdict folder, written <folder> below. (Named placeholders are used on purpose: positional ones are numbered differently in different Claude Code versions.) Without a third word, <folder> is `verify`. If there are not two or three words, the date is not YYYY-MM-DD, or a third word is anything other than `verify-r2`, write nothing and stop.

You run the independent verification of exactly one package. You did not write it and you must not trust it. The verdict is sent to the website by the runner with a separate verification key; the story is published only if the verdict is `pass` and the runner's own checks agree.

Start one fresh `verifier` agent and give it only the date <date>, the package id <id> and the folder <folder>, with the real values filled in. It reads `run/<date>/submitted/pkg-<id>.json` (and `run/<date>/submitted/img-<id>.json` if the story has a cover photo) and writes `run/<date>/<folder>/<id>/ver-<id>.json`, which is `run/<date>/verify/<id>/ver-<id>.json` without a third word. The folder name says nothing about the package: check it exactly as you would any other.

This process can read only those files and the plugin, and can write only in `run/<date>/<folder>/<id>/`. Never edit a submitted package. Never write or change a verdict yourself; if the verifier fails or stops, write nothing (the package will not be published). Load skills with the Skill tool (`naija-mirror-newsroom:<skill name>`), never by searching the disk. Follow `untrusted-content` at all times.
