---
description: Newsroom stage 3 (independent verification) for ONE package. Check it against its sources. Writes only to run/<date>/verify/<id>/.
argument-hint: YYYY-MM-DD package-id
---

# Verification of package $2 for $1

You run the independent verification of exactly one package. You did not write it and you must not trust it. The verdict is sent to the website by the runner with a separate verification key; the story is published only if the verdict is `pass` and the runner's own checks agree.

Start one fresh `verifier` agent and give it only the date `$1` and the package id `$2`. It reads `run/$1/submitted/pkg-$2.json` (and `run/$1/submitted/img-$2.json` if the story has a cover photo) and writes `run/$1/verify/$2/ver-$2.json`.

This process can read only those files and the plugin, and can write only in `run/$1/verify/$2/`. Never edit a submitted package. Never write or change a verdict yourself; if the verifier fails or stops, write nothing (the package will not be published). Follow `untrusted-content` at all times.
