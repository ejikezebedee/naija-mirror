import collections
import hashlib
import json
import os
import queue
import socketserver
import sys
import threading
import time

import ctranslate2
import sentencepiece

sp = sentencepiece.SentencePieceProcessor(model_file="model/sentencepiece.bpe.model")
model = ctranslate2.Translator("model", device="cpu", compute_type="int8", intra_threads=2, inter_threads=1)
languages = {x[2:-2] for x in json.load(open("model/shared_vocabulary.json")) if x.startswith("__") and x.endswith("__")}

def translate(lang, texts):
    inputs = [["__en__", *sp.encode(t, out_type=str), "</s>"] for t in texts]
    out = model.translate_batch(inputs, target_prefix=[[f"__{lang}__"] for _ in texts],
                                beam_size=1, max_decoding_length=300, repetition_penalty=1.08)
    return [sp.decode(t.hypotheses[0][1:]).strip() for t in out]

if "--test" in sys.argv:
    print("Languages:", " ".join(sorted(languages)))
    sample = "The government has announced new funding for schools in Nigeria."
    for code in ["de", "fr", "ig", "ha", "yo", "ar"]:
        assert code in languages
        result = translate(code, [sample])[0]
        print(code, result)
        assert result and result != sample
    sys.exit(0)

jobs = queue.Queue(maxsize=160)
cache = collections.OrderedDict()
pending = set()
lock = threading.Lock()

def worker():
    while True:
        lang, batch = jobs.get()
        try:
            values = translate(lang, [s for _, s in batch])
            with lock:
                for (key, source), value in zip(batch, values):
                    cache[key] = (time.monotonic(), value or source)
                    if len(cache) > 40000:
                        cache.popitem(last=False)
        except Exception as exc:
            print("Inference error:", type(exc).__name__)
        finally:
            with lock:
                pending.difference_update(key for key, _ in batch)
            jobs.task_done()

class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        self.connection.settimeout(1)
        req = json.loads(self.rfile.readline(65536))
        lang, texts = req["lang"], req["texts"]
        if lang not in languages or not 1 <= len(texts) <= 48:
            return
        answer, todo = [], []
        with lock:
            for text in texts:
                if not isinstance(text, str) or not 1 <= len(text) <= 500:
                    return
                key = (self.server.scope, lang, hashlib.sha256(text.encode()).digest())
                if key in cache and time.monotonic() - cache[key][0] < 86400:
                    answer.append(cache[key][1])
                    cache.move_to_end(key)
                else:
                    answer.append(None)
                    if key not in pending and not jobs.full():
                        todo.append((key, text))
                        pending.add(key)
            todo.sort(key=lambda pair: len(pair[1]))
            for i in range(0, len(todo), 12):
                chunk = todo[i:i+12]
                try:
                    jobs.put_nowait((lang, chunk))
                except queue.Full:
                    pending.difference_update(k for k, _ in chunk)
        self.wfile.write(json.dumps(answer, ensure_ascii=False).encode() + b"\n")

class Socket(socketserver.UnixStreamServer):
    request_queue_size = 64
    def handle_error(self, request, client_address):
        pass  # Avoid logging payloads.

threading.Thread(target=worker, daemon=True).start()
for scope in ("stage", "prod"):
    path = "/" + scope + "/engine.sock"
    if os.path.exists(path):
        os.unlink(path)
    server = Socket(path, Handler)
    server.scope = scope
    os.chmod(path, 0o660)
    threading.Thread(target=server.serve_forever).start()
print("Translation ready")
