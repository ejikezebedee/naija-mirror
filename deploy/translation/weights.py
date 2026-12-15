"""Download model data only. Do not execute repository code."""
import hashlib
import json
from pathlib import Path
import shutil
import urllib.request as web

repo = 'mydubber-org/m2m100-418M-ct2-int8'
with web.urlopen('https://huggingface.co/api/models/' + repo, timeout=30) as f:
    rev = json.load(f)['sha']
print('Revision', rev, flush=True)
if not rev.startswith('71ff251'):
    raise RuntimeError('Model revision changed')
Path('model').mkdir()
for name in ['config.json', 'LICENSE', 'sentencepiece.bpe.model', 'shared_vocabulary.json', 'model.bin']:
    path = Path('model', name)
    url = f'https://huggingface.co/{repo}/resolve/{rev}/{name}?download=true'
    with web.urlopen(url, timeout=180) as src, path.open('wb') as dst:
        shutil.copyfileobj(src, dst)
    with path.open('rb') as f:
        digest = hashlib.file_digest(f, 'sha256').hexdigest()
    print(name, digest, flush=True)
    if name == 'model.bin' and digest != '590e9c7e229e84de8affe7b15487660a286d3d76e44a4ca10e33099b198d9a76':
        raise RuntimeError('Unexpected translation weights')
