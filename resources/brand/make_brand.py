"""Builds the web brand assets from resources/brand/logo-source.webp. Run from the repo root."""
import sys
from collections import deque
from PIL import Image, ImageFilter

SRC = 'resources/brand/logo-source.webp'
OUT = 'public/brand/'
PAPER = (250, 248, 242)      # --paper (light)
INK_DARK_THEME = (238, 234, 225)  # --ink in dark theme

im = Image.open(SRC).convert('RGB')
W, H = im.size
px = im.load()
bg = (254, 249, 247)

def dist(c):
    return max(abs(c[0]-bg[0]), abs(c[1]-bg[1]), abs(c[2]-bg[2]))

# 1. Flood-fill the background from the borders (only near-background pixels), so white areas
#    enclosed inside the emblem (the cap, the photo) stay opaque.
TOL = 18
bgmask = Image.new('L', (W, H), 0)
bm = bgmask.load()
q = deque()
for x in range(W):
    q.append((x, 0)); q.append((x, H-1))
for y in range(H):
    q.append((0, y)); q.append((W-1, y))
while q:
    x, y = q.popleft()
    if bm[x, y] or dist(px[x, y]) > TOL:
        continue
    bm[x, y] = 255
    if x > 0: q.append((x-1, y))
    if x < W-1: q.append((x+1, y))
    if y > 0: q.append((x, y-1))
    if y < H-1: q.append((x, y+1))

# Letter counters (inside "a", "o", "e") are enclosed, so the flood fill cannot reach them. In the
# wordmark (right of the emblem, x >= 480 in the source) every near-background pixel is background.
for y in range(H):
    for x in range(480, W):
        if not bm[x, y] and dist(px[x, y]) <= TOL:
            bm[x, y] = 255

# 2. Edges: pixels in a thin band next to the background are anti-aliased mixes of ink and the
#    off-white background. Estimate their coverage from the colour distance and "unmix" the
#    background so no light halo remains on dark backgrounds.
band = bgmask.filter(ImageFilter.MaxFilter(9))  # 4px around the background
bandp = band.load()
alpha = Image.new('L', (W, H), 255)
a = alpha.load()
out = im.copy(); op = out.load()
D = 110.0
for y in range(H):
    for x in range(W):
        if bm[x, y]:
            a[x, y] = 0
            continue
        if not bandp[x, y]:
            continue
        c = px[x, y]
        al = min(1.0, dist(c) / D)
        if al >= 1.0:
            continue
        a[x, y] = int(al * 255)
        if al > 0.02:
            op[x, y] = tuple(max(0, min(255, int((c[i] - (1 - al) * bg[i]) / al))) for i in range(3))
im = out
rgba = im.copy(); rgba.putalpha(alpha)
bbox = alpha.point(lambda v: 255 if v > 8 else 0).getbbox()
pad = 6
bbox = (max(bbox[0]-pad, 0), max(bbox[1]-pad, 0), min(bbox[2]+pad, W), min(bbox[3]+pad, H))
logo = rgba.crop(bbox)
print('logo bbox', bbox, logo.size)

# The vertical divider sits between emblem and wordmark; find the emblem's right edge in the crop
# by looking for the first mostly-empty column after x=400 (source coordinates ~490-520).
lw, lh = logo.size
la = logo.getchannel('A').load()
cols = [sum(1 for y in range(lh) if la[x, y] > 40) for x in range(lw)]
split = next(x for x in range(380, lw) if cols[x] <= 2)
print('emblem/wordmark split at', split)

# 3. Dark-theme variant: black wordmark letters ("The", "Mirror", divider) become light ink.
dark = logo.copy()
dp = dark.load()
for y in range(lh):
    for x in range(split - 4, lw):
        r, g, b, al = dp[x, y]
        if al == 0:
            continue
        lum = 0.299*r + 0.587*g + 0.114*b
        greenish = g > r + 25 and g > b + 25
        if lum < 140 and not greenish:
            t = 1 - lum / 140  # how "black" the pixel is
            dp[x, y] = tuple(int(INK_DARK_THEME[i] * t + (r, g, b)[i] * (1 - t)) for i in range(3)) + (al,)

def save(img, name, width=None, fmt=('webp', 'png')):
    if width:
        img = img.resize((width, round(img.size[1] * width / img.size[0])), Image.LANCZOS)
    for f in fmt:
        if f == 'webp':
            img.save(OUT + name + '.webp', 'WEBP', quality=88, method=6)
        elif f == 'png':
            img.save(OUT + name + '.png', 'PNG', optimize=True)
    return img

save(logo, 'logo', 960)
save(dark, 'logo-dark', 960)
save(logo, 'logo-480', 480)
save(dark, 'logo-dark-480', 480)

# 4. Emblem (N + photo) for icons: square, on paper background for opaque icons.
emblem = logo.crop((0, 0, split, lh))
eb = emblem.getchannel('A').point(lambda v: 255 if v > 8 else 0).getbbox()
emblem = emblem.crop(eb)
ew, eh = emblem.size
side = int(max(ew, eh) * 1.08)
sq = Image.new('RGBA', (side, side), (0, 0, 0, 0))
sq.paste(emblem, ((side - ew) // 2, (side - eh) // 2), emblem)
save(sq, 'emblem-512', 512, ('png', 'webp'))
opaque = Image.new('RGBA', sq.size, PAPER + (255,)); opaque.alpha_composite(sq)
opaque = opaque.convert('RGB')
opaque.resize((180, 180), Image.LANCZOS).save(OUT + 'apple-touch-icon.png', optimize=True)
opaque.resize((192, 192), Image.LANCZOS).save(OUT + 'icon-192.png', optimize=True)
opaque.resize((512, 512), Image.LANCZOS).save(OUT + 'icon-512.png', optimize=True)
opaque.resize((800, 800), Image.LANCZOS).save(OUT + 'social-profile-800.png', optimize=True)
sq.resize((32, 32), Image.LANCZOS).save(OUT + 'favicon-32.png', optimize=True)
sq.save('public/favicon.ico', sizes=[(16, 16), (32, 32), (48, 48)])

# 5. Default social sharing image 1200x630 and a wide social banner 1500x500 (paper background).
def banner(w, h, logo_w, name):
    canvas = Image.new('RGBA', (w, h), PAPER + (255,))
    l = logo.resize((logo_w, round(logo.size[1] * logo_w / logo.size[0])), Image.LANCZOS)
    canvas.alpha_composite(l, ((w - l.size[0]) // 2, (h - l.size[1]) // 2))
    canvas.convert('RGB').save(OUT + name + '.jpg', quality=88, optimize=True, progressive=True)
banner(1200, 630, 1000, 'og-default')
banner(1500, 500, 1200, 'social-banner')

# 6. Email / newsletter header: 600px wide, white background (many mail clients ignore transparency).
mail = Image.new('RGBA', (logo.size[0] + 80, logo.size[1] + 60), (255, 255, 255, 255))
mail.alpha_composite(logo, (40, 30))
mail = mail.convert('RGB'); mail = mail.resize((600, round(mail.size[1] * 600 / mail.size[0])), Image.LANCZOS)
mail.save(OUT + 'email-header.png', optimize=True)
print('done')
