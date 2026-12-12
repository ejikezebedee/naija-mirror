---
name: copyright-guard
description: Copyright, plagiarism and image-licensing rules for The Naija Mirror — original wording, quote limits, credit, and which Wikimedia Commons licences may be used. Use when writing, verifying or choosing images.
---

# Copyright guard

## Text
* Write every article in your own words and your own structure. Reorganise, do not paraphrase sentence by sentence.
* No run of 12 or more consecutive words may match any source (the server checks against the excerpts; the verifier checks the pages). Keep a margin of **at most 8 consecutive words** the same as any excerpt or any sentence you read on the page; the words inside a declared quotation introduced by a speech word ("said", "told" ...) in the same sentence do not count, as on the server. The sentence that reports an excerpt's fact is where copying happens (all four copied runs the server found on 2026-12-12 came from the package's own excerpts): rebuild it with the attribution first, a different verb and order, and clauses split or merged, keeping names and figures exact. The server names only the first copied run it finds, so after rewording one sentence check the whole text again.
* Direct quotes: at most one per source, at most 14 words, in quotation marks, attributed to the speaker and the outlet that reported it. Every quoted passage anywhere in the story (headline and summary included, any quote marks, and single-quoted phrases of 3 or more words) must be listed in the package's `quotes` and appear in that source's excerpt. Do not put words in quotation marks for emphasis or for "so-called" terms; write them plainly instead. A Markdown block quote (`> ...`) counts as a quotation too.
* Facts are free to report; expression is not. Headlines, intros and analysis from other outlets are expression: never reuse them.
* Credit every source at the end of the body.

## Images
* Only Wikimedia Commons files with: CC0, Public domain (incl. US government works marked PD), CC BY (any version), CC BY-SA (any version). Never NC (non-commercial — the site carries ads), never ND, never "fair use", never unknown.
* Never use photos from news sites, agencies (AFP, Reuters, AP, Getty), social media or Google Images — even with credit.
* Credit line: "Photo: <author>, <licence>, via Wikimedia Commons". The server writes it from the file page; it must agree with what you saw.
* Alt text describes the picture itself. A file photo of a person or place is fine and is described as such; a photo of a different event must never be presented as this event.
* Alt text and caption are plain text without quotation marks; the caption states no figure except the year the photo was taken (see the `image-rights` agent for the exact forms).
* Logos and trademarks only to identify the organisation, never edited.
* No suitable free image → `{ "none": true }`: the site shows its section card (text only, clearly not a photograph). Never choose a misleading photo to avoid this.
