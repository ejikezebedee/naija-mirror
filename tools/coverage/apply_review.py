"""Applies an outlet-quality review (tools/coverage/outlet-review-<date>.json) to the newsroom's outlet registry.

Run after merge_outlets.py, then regenerate the outlet pages:
  python -I tools/coverage/apply_review.py tools/coverage/outlet-review-2026-12-13.json
  node newsroom-plugin/bin/nm-coverage.mjs write

Each reviewed outlet is found by its website. The verdict decides what happens to it:
  reject                -> removed from the registry.
  hold                  -> stays listed with status "hold" and quality "hold". The runner never submits a story citing it
                           (nm-run.mjs, heldSources), and the outlet pages say it is never a source.
  approve_with_caution  -> quality "caution": a lead source whose claims are credited and corroborated (quality_kind and
                           quality_note say why). Its status is unchanged and stories are not refused for citing it.
  approve               -> quality "approved".
Running it again gives the same registry.
"""
import json, os, sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
REGISTRY = os.path.join(ROOT, 'newsroom-plugin', 'skills', 'source-intelligence', 'references', 'outlet-registry.json')
QUALITY = {'approve': 'approved', 'approve_with_caution': 'caution', 'hold': 'hold'}


def host(url):
    return url.lower().split('//', 1)[1].split('/', 1)[0].split(':', 1)[0].removeprefix('www.')


def apply(review_file):
    review = json.load(open(review_file, encoding='utf-8'))
    date = review['reviewed'][:10]
    by_host = {host(o['url']): o for o in review['outlets']}
    registry = json.load(open(REGISTRY, encoding='utf-8'))
    seen, removed = set(), []
    # Places' outlets and, since 14 December 2026, the subject lists' sources (registry['subjects']).
    lists = [(place['name'], place, 'outlets') for place in registry['places']]
    lists += [(subject['name'], subject, 'sources') for subject in registry.get('subjects', [])]
    for name, holder, key in lists:
        kept = []
        for outlet in holder[key]:
            r = by_host.get(host(outlet['url']))
            if r is None:
                kept.append(outlet)
                continue
            seen.add(host(outlet['url']))
            if r['verdict'] == 'reject':
                removed.append(f"{outlet['name']} ({name})")
                continue
            for key in ('quality', 'quality_kind', 'quality_note', 'quality_reviewed'):
                outlet.pop(key, None)
            if outlet['status'] == 'hold' and r['verdict'] != 'hold':
                outlet['status'] = 'unconfirmed'
            outlet['quality'] = QUALITY[r['verdict']]
            outlet['quality_kind'] = r['kind']
            if r['verdict'] in ('hold', 'approve_with_caution'):
                outlet['quality_note'] = r['reasons']
            outlet['quality_reviewed'] = date
            if r['verdict'] == 'hold':
                outlet['status'] = 'hold'
            kept.append(outlet)
        holder[key] = kept
    missing = sorted(set(by_host) - seen - {host(o['url']) for o in review['outlets'] if o['verdict'] == 'reject'})
    if missing:
        sys.exit(f'reviewed outlets not in the registry: {missing}')
    outlets = [o for p in registry['places'] for o in p['outlets']]
    registry['counts'] = {'places': len(registry['places']), 'outlets': len(outlets),
                          'unconfirmed': sum(1 for o in outlets if o['status'] == 'unconfirmed'),
                          'hold': sum(1 for o in outlets if o['status'] == 'hold')}
    if 'subjects' in registry:
        registry['counts']['subjects'] = len(registry['subjects'])
        registry['counts']['subject_sources'] = sum(len(x['sources']) for x in registry['subjects'])
    note = (f' Outlets with a "quality" field were reviewed on {date} (tools/coverage/outlet-review-{date}.json): "approved";'
            ' "caution" (a lead source: credit it and corroborate its claims; quality_note says why); "hold" (status "hold":'
            ' never a source for automatic publishing). Rejected outlets were removed.')
    if 'Outlets with a "quality" field' not in registry['method']:
        registry['method'] += note
    with open(REGISTRY, 'w', encoding='utf-8', newline='\n') as f:
        f.write(json.dumps(registry, ensure_ascii=False, indent=1))
    return removed, registry['counts']


if __name__ == '__main__':
    print(apply(sys.argv[1]))
