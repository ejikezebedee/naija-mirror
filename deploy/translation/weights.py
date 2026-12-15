"""Download model data only. Do not execute repository code."""
import hashlib
from pathlib import Path
import shutil
import urllib.request as web

repo = 'mydubber-org/m2m100-418M-ct2-int8'
rev = '71ff251591f41fa743595db5577a144460d77296'
expected = {
    "config.json": "72901fbd8abd89fb5cf4a388f26fc681f5c4c58a1e1a88b30b879f107270e7ee",
    "LICENSE": "52412d7bc7ce4157ea628bbaacb8829e0a9cb3c58f57f99176126bc8cf2bfc85",
    "sentencepiece.bpe.model": "d8f7c76ed2a5e0822be39f0a4f95a55eb19c78f4593ce609e2edbc2aea4d380a",
    "shared_vocabulary.json": "18916ac68f9ac8fbd5250ca603dcb3861aac8672924d93a8dadc82eb3147f941",
    "model.bin": "590e9c7e229e84de8affe7b15487660a286d3d76e44a4ca10e33099b198d9a76"
}
Path('model').mkdir()
for name in expected:
    path = Path('model', name)
    url = f'https://huggingface.co/{repo}/resolve/{rev}/{name}?download=true'
    with web.urlopen(url, timeout=180) as src, path.open('wb') as dst:
        shutil.copyfileobj(src, dst)
    with path.open('rb') as f:
        digest = hashlib.file_digest(f, 'sha256').hexdigest()
    print(name, digest, flush=True)
    if digest != expected[name]:
        raise RuntimeError('Unexpected translation file: ' + name)
