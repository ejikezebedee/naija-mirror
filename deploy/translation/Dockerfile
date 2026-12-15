FROM python:3.11-slim-bookworm
ENV PYTHONDONTWRITEBYTECODE=1 OPENBLAS_NUM_THREADS=1 OMP_NUM_THREADS=2
RUN apt-get update && apt-get install -y --no-install-recommends libgomp1 ca-certificates && rm -rf /var/lib/apt/lists/* \
 && pip install --no-cache-dir --only-binary=:all: ctranslate2==4.6.0 sentencepiece==0.2.1 numpy==2.2.6
WORKDIR /opt/translation
COPY weights.py .
RUN python weights.py
COPY engine.py .
USER 65534:65534
CMD ["python", "-u", "engine.py"]
