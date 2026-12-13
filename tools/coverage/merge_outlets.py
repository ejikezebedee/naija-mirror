"""Merges the outlets of the world-coverage list of 12 December 2026 (tools/coverage/outlets-2026-12-12.json) into the
newsroom's outlet registry (newsroom-plugin/skills/source-intelligence/references/outlet-registry.json), adding only
outlets the registry does not already have. An outlet is a duplicate when its website (host without "www.", or the
same registrable domain) or its name is already listed for the same place, or its website is listed for any place.
Outlets on international media or on a website the server refuses are skipped.

  python -I tools/coverage/merge_outlets.py candidates <candidates.json>      # what would be added
  node tools/coverage/check_homepages.mjs <candidates.json> <checks.json>      # opens each home page once
  python -I tools/coverage/merge_outlets.py merge <candidates.json> <checks.json>
  node newsroom-plugin/bin/nm-coverage.mjs write                              # regenerates the outlet pages
"""
import json, os, re, sys, unicodedata
from urllib.parse import urlparse

ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
REGISTRY = os.path.join(ROOT, 'newsroom-plugin', 'skills', 'source-intelligence', 'references', 'outlet-registry.json')
SOURCE = os.path.join(ROOT, 'tools', 'coverage', 'outlets-2026-12-12.json')
SLUG = {'united-states-virgin-islands': 'us-virgin-islands'}
LANG = {'en': 'English', 'fr': 'French', 'es': 'Spanish', 'ar': 'Arabic', 'pt': 'Portuguese', 'nl': 'Dutch', 'ru': 'Russian',
        'so': 'Somali', 'mn': 'Mongolian', 'da': 'Danish', 'kl': 'Greenlandic', 'ti': 'Tigrinya', 'sw': 'Swahili', 'el': 'Greek',
        'ht': 'Haitian Creole', 'pap': 'Papiamento'}
OWNERSHIP = {'independent': 'private', 'investigative': 'private', 'partisan': 'private', 'exile': 'exile', 'public': 'public broadcaster',
             'state': 'state', 'wire': 'state', 'aggregator': 'unknown'}
INTERNATIONAL = re.compile(r'(^|\.)(bbc\.(com|co\.uk)|reuters\.com|apnews\.com|afp\.com|aljazeera\.(com|net)|cnn\.com|france24\.com|rfi\.fr|dw\.com|voanews\.com|jeuneafrique\.com|africanews\.com)$', re.I)
ABROAD = re.compile(r'based in (Spain|Paris|France|the Netherlands|Amsterdam|London|the UK|the United Kingdom|the US|the United States|Costa Rica|Washington)|datelines read Amsterdam|hosted on a South African domain|run from South Africa|\bin exile\b|\bdiaspora\b|outside the country', re.I)
SECOND_LEVEL = {'co', 'com', 'org', 'net', 'gov', 'ac', 'edu', 'news', 'info', 'gouv', 'go', 'or', 'ne', 'nic', 'web', 'gob', 'mil'}


def host(url):
    return (urlparse(url).hostname or '').lower().removeprefix('www.')


def domain(h):
    parts = h.split('.')
    if len(parts) >= 3 and len(parts[-1]) == 2 and parts[-2] in SECOND_LEVEL:
        return '.'.join(parts[-3:])
    return '.'.join(parts[-2:])


def norm(name):
    name = unicodedata.normalize('NFKD', name).encode('ascii', 'ignore').decode().lower()
    name = re.sub(r'\(.*?\)', ' ', name)
    return re.sub(r'[^a-z0-9]+', '', re.sub(r'^the\s+', '', name.strip()))


def refused_hosts():
    hosts = set()
    for file, keys in (('newsroom_api.php', ('blocklist', 'copy_hosts')), ('autonomist_movements.php', ('movement_domains',))):
        text = open(os.path.join(ROOT, 'config', file), encoding='utf-8').read()
        for key in keys:
            m = re.search(r"'%s' => (?:[^\[]*\?: )?\[([^\]]*)\]" % key, text)
            hosts.update(re.findall(r"'([^']+)'", m.group(1)) if m else [])
    return hosts


def candidates():
    registry = json.load(open(REGISTRY, encoding='utf-8'))
    source = json.load(open(SOURCE, encoding='utf-8'))
    places = {p['slug']: p for p in registry['places']}
    every_host = {host(o['url']) for p in registry['places'] for o in p['outlets']}
    refused = refused_hosts()
    out, skipped = [], {'duplicate': 0, 'international': 0, 'refused': 0, 'no place': 0}
    entries = [(p['slug'], o) for p in source['places'] for o in p['outlets']]
    entries += [(m['slug'], o) for m in source['movements'] for o in m.get('extra_outlets', [])]
    for slug, o in entries:
        slug = SLUG.get(slug, slug)
        if slug not in places:
            skipped['no place'] += 1
            continue
        h = host(o['url'])
        listed = places[slug]['outlets'] + [c for c in out if c['place'] == slug]
        if (h in every_host or any(domain(host(x['url'])) == domain(h) or norm(x['name']) == norm(o['name']) for x in listed)
                or any(host(c['url']) == h for c in out)):
            skipped['duplicate'] += 1
            continue
        if INTERNATIONAL.search(h):
            skipped['international'] += 1
            continue
        if any(h == r or h.endswith('.' + r) for r in refused):
            skipped['refused'] += 1
            continue
        out.append({'place': slug, **o})
    return out, skipped


def merge(cands, checks):
    registry = json.load(open(REGISTRY, encoding='utf-8'))
    places = {p['slug']: p for p in registry['places']}
    added, dropped = 0, []
    for c in cands:
        r = checks.get(c['url'], {})
        final = r.get('final') or c['url']
        shown = r.get('site') or r.get('title') or ''
        # An address that now lands on another website which does not name the outlet (a lapsed domain, a rebrand we
        # have not checked) is left out.
        if domain(host(final)) != domain(host(c['url'])) and not r.get('confirmed'):
            dropped.append(f"{c['name']} ({c['url']} -> {final})")
            continue
        langs = c['languages']
        english = 'yes' if langs[:1] == ['en'] else 'partial' if 'en' in langs else 'no'
        ownership = OWNERSHIP[c['kind']]
        note = c['note']
        if ownership == 'private' and ABROAD.search(note):
            ownership = 'foreign-run'
        notes = f"{note} Added on 13 December 2026 from the world-coverage list of 12 December (kind: {c['kind']})."
        if host(final) != host(c['url']):
            notes += f" The listed address {c['url']} redirected to this one."
        if r.get('confirmed'):
            status = 'confirmed'
            checked = f"fetched homepage 2026-12-13 (HTTP {r['status']}); its title or site name, \"{shown}\", names the outlet"
        else:
            status = 'unconfirmed'
            if r.get('status', 0) and r['status'] < 400:
                checked = f"fetched homepage 2026-12-13 (HTTP {r['status']}), but its title or site name (\"{shown}\") does not name the outlet; open it before use"
            elif r.get('status') == 403:
                checked = 'homepage refused an automated request on 2026-12-13 (HTTP 403); open it before use'
            else:
                checked = f"homepage did not answer on 2026-12-13 ({r.get('error') or 'HTTP ' + str(r.get('status'))}); confirm the address before use"
        places[c['place']]['outlets'].append({
            'name': c['name'], 'url': final, 'language': ', '.join(LANG[l] for l in langs), 'english': english,
            'ownership': ownership, 'notes': notes, 'status': status, 'checked': checked,
        })
        added += 1
    outlets = [o for p in registry['places'] for o in p['outlets']]
    registry['counts'] = {'places': len(registry['places']), 'outlets': len(outlets),
                          'unconfirmed': sum(1 for o in outlets if o['status'] != 'confirmed')}
    if 'world-coverage list' not in registry['method']:
        registry['method'] += (' Outlets whose notes say "Added on 13 December 2026" come from a second, separate list (the'
                               ' world-coverage list of 12 December 2026) and were checked on 13 December by opening each home page'
                               ' once: "confirmed" only when the page answered and its title or site name (not its address) names the outlet.')
    with open(REGISTRY, 'w', encoding='utf-8', newline='\n') as f:
        f.write(json.dumps(registry, ensure_ascii=False, indent=1))  # the registry's own format: no final newline
    return added, registry['counts'], dropped


if __name__ == '__main__':
    if sys.argv[1] == 'candidates':
        cands, skipped = candidates()
        json.dump(cands, open(sys.argv[2], 'w', encoding='utf-8', newline='\n'), ensure_ascii=False, indent=1)
        print(len(cands), 'to add;', skipped)
    else:
        print(merge(json.load(open(sys.argv[2], encoding='utf-8')), json.load(open(sys.argv[3], encoding='utf-8'))))
