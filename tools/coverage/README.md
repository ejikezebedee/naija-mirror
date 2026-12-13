# Outlet merge of 13 December 2026

The newsroom's outlet registry (`newsroom-plugin/skills/source-intelligence/references/outlet-registry.json`) was
extended with the outlets of a second, separate list compiled on 12 December 2026 (`outlets-2026-12-12.json`, the
world-coverage list: 515 local outlets for the same places). Only outlets the registry did not already have were added.

| File | What it is |
|---|---|
| `outlets-2026-12-12.json` | The second list, as compiled (places, movements and their outlets, with each outlet's languages and kind). |
| `merge_outlets.py` | Picks the outlets the registry lacks (not the same website, domain or name for that place, not a website listed anywhere in the registry, not international media, not a website the server refuses) and writes them in the registry's format. |
| `check_homepages.mjs` | Opens each candidate's home page once and records its title and site name; an outlet is confirmed only when one of them names it. `homepage-check-2026-12-13.json` is the result of 13 December 2026. |

Result on 13 December 2026: 135 candidates (387 already listed, 1 international, 1 on a refused website, 3 for
places the registry does not have); 132 added (88 confirmed: the home page answered and its title or site name, not
its address, names the outlet; 44 unconfirmed: refused automated requests, did not answer, or the page's title and
site name do not name the outlet). 3 were left out because their address now lands on another website (one of them a
gambling site). The registry went from 540 to 672
outlets. Each added outlet's notes say "Added on 13 December 2026".

Repeat (from the repository root):

```sh
python -I tools/coverage/merge_outlets.py candidates <scratch>/candidates.json
node tools/coverage/check_homepages.mjs <scratch>/candidates.json tools/coverage/homepage-check-<date>.json
python -I tools/coverage/merge_outlets.py merge <scratch>/candidates.json tools/coverage/homepage-check-<date>.json
node newsroom-plugin/bin/nm-coverage.mjs write
node --test newsroom-plugin/tests/*.test.mjs
```

The check script sends one ordinary request to each outlet's public home page and collects nothing else.
