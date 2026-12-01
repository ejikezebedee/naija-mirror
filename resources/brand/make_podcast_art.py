"""Builds the default podcast artwork from the official logo. Run from the repo root after make_brand.py.

Output (committed): public/brand/podcast-artwork.jpg (3000 x 3000, RGB JPEG, as Apple Podcasts and Spotify require:
square, 1400-3000 px) and public/brand/podcast-artwork-600.jpg (for pages). The newsroom can replace it with its own
artwork in Publisher settings -> Podcast.
"""
from PIL import Image, ImageDraw, ImageFont

OUT = 'public/brand/'
SIZE = 3000
PAPER = (250, 248, 242)   # --paper
INK = (28, 32, 29)        # --ink
ACCENT = (139, 38, 44)    # --accent
NAV = (23, 43, 36)        # --nav (dark green)


def font(candidates, size):
    for name in candidates:
        try:
            return ImageFont.truetype(name, size)
        except OSError:
            continue
    raise SystemExit('No serif font found; install Georgia or DejaVu Serif.')


SERIF_BOLD = ['georgiab.ttf', 'Georgia Bold.ttf', 'DejaVuSerif-Bold.ttf']
SANS_BOLD = ['arialbd.ttf', 'Arial Bold.ttf', 'DejaVuSans-Bold.ttf']

canvas = Image.new('RGB', (SIZE, SIZE), PAPER)
draw = ImageDraw.Draw(canvas)

# Dark band at the bottom with the word PODCAST; thin accent rule above it.
band_top = 1880
draw.rectangle([0, band_top, SIZE, SIZE], fill=NAV)
draw.rectangle([0, band_top - 36, SIZE, band_top], fill=ACCENT)

# Official logo (emblem + wordmark, transparent PNG from make_brand.py), as large as fits with margins.
logo = Image.open(OUT + 'logo.png').convert('RGBA')
target_w = 2560
logo = logo.resize((target_w, round(logo.size[1] * target_w / logo.size[0])), Image.LANCZOS)
canvas.paste(logo, ((SIZE - logo.size[0]) // 2, (band_top - 36 - logo.size[1]) // 2 + 60), logo)

word = 'PODCAST'
f = font(SANS_BOLD, 430)
spacing = 60
widths = [draw.textlength(ch, font=f) for ch in word]
total = sum(widths) + spacing * (len(word) - 1)
x = (SIZE - total) / 2
y = band_top + (SIZE - band_top) / 2
for ch, w in zip(word, widths):
    draw.text((x, y), ch, font=f, fill=(248, 247, 241), anchor='lm')
    x += w + spacing

canvas.save(OUT + 'podcast-artwork.jpg', 'JPEG', quality=90, optimize=True, progressive=True)
canvas.resize((600, 600), Image.LANCZOS).save(OUT + 'podcast-artwork-600.jpg', 'JPEG', quality=86, optimize=True, progressive=True)
print('done')
