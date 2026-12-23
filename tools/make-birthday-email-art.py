#!/usr/bin/env python3
"""tools/make-birthday-email-art.py — draws the birthday email's pictures
(lib/email/templates/birthday.php) into assets/site/email/: birthday-head.gif
and birthday-foot.gif, each with a PNG of its first frame for Outlook, which
shows only a GIF's first frame (docs/emails.md, "Illustrations and the Outlook
fallback"). The look is the member's birthday card (BirthdayGifts::cardPng).

    python3 tools/make-birthday-email-art.py      (needs Pillow)
"""
import math
import os
from PIL import Image, ImageDraw

OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'assets', 'site', 'email')


# ── The birthday panel (ADR 0113): the member's birthday card, come to life ──
# The email's dark panel is the card (BirthdayGifts::cardPng) in motion: night,
# a warm glow, the seal, and the card's own confetti falling slowly. The gold
# frame is the email's table border and the name is live text, so only two
# pictures are drawn: the head (the seal) and the foot (a strip of confetti).
# Shown 526px wide (inside the frame), shipped at 2x, drawn at 4x. Every motion
# completes whole cycles, so the loop has no seam.
import random

NIGHT, GLOW = (0x11, 0x10, 0x14), (0x4A, 0x2C, 0x10)
CARD_GOLD, CARD_DEEP, CARD_CREAM = (0xF3, 0xB4, 0x16), (0xC9, 0x8A, 0x0B), (0xF5, 0xED, 0xDA)
CARD_CONF = [CARD_GOLD, CARD_GOLD, CARD_DEEP, CARD_CREAM, (0xE0, 0x7A, 0x5F), (0x2A, 0x9D, 0x8F)]
PW, DRAW, SHIP = 526, 4, 2
FRAMES, MS = 40, 90
SEAL = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'assets', 'site', 'av-seal-256.png')


def confetti(d, t, w, h, n, seed, keep_clear=None):
    rnd = random.Random(seed)
    for k in range(n):
        x0 = rnd.uniform(8, w - 8); y0 = rnd.uniform(0, h); col = rnd.choice(CARD_CONF)
        kind = rnd.randint(0, 2); ln = rnd.uniform(5, 13); wd = rnd.uniform(2, 4); a0 = rnd.uniform(0, 6.28)
        spin = rnd.choice((1, -1)); sway = rnd.uniform(3, 8)
        y = (y0 + t * (h + 24)) % (h + 24) - 12
        x = x0 + sway * math.sin(2 * math.pi * t + a0)
        if keep_clear and keep_clear(x, y):
            continue
        if kind == 0:
            r = wd * 0.9
            d.ellipse([(x - r) * DRAW, (y - r) * DRAW, (x + r) * DRAW, (y + r) * DRAW], fill=col)
            continue
        if kind == 2:
            wd = wd / 2 + 0.6
        a = a0 + spin * 2 * math.pi * t
        sq = 0.35 + 0.65 * abs(math.cos(2 * math.pi * t + a0))   # turning in the air
        dx, dy = math.cos(a), math.sin(a)
        pts = []
        for u, v in ((-1, -1), (1, -1), (1, 1), (-1, 1)):
            pts.append(((x + u * ln / 2 * dx - v * wd * sq / 2 * dy) * DRAW, (y + u * ln / 2 * dy + v * wd * sq / 2 * dx) * DRAW))
        d.polygon(pts, fill=col)


def glow(im, cx, cy, rx, ry):
    """The card's warm glow: night to amber-brown at the centre, smooth."""
    g = Image.new('RGB', (160, 160))
    gp = g.load()
    for y in range(160):
        for x in range(160):
            r = math.hypot((x - 80) / 80, (y - 80) / 80)
            t = max(0.0, 1 - r) ** 1.6
            gp[x, y] = tuple(int(NIGHT[i] + (GLOW[i] - NIGHT[i]) * t) for i in range(3))
    g = g.resize((int(rx * 2 * DRAW), int(ry * 2 * DRAW)), Image.BICUBIC)
    im.paste(g, (int((cx - rx) * DRAW), int((cy - ry) * DRAW)))


def head_frame(t, seal):
    w, h = PW, 150
    im = Image.new('RGB', (w * DRAW, h * DRAW), NIGHT)
    glow(im, w / 2, 82, 96, 66)
    d = ImageDraw.Draw(im)
    sx, sy, sr = w / 2, 80, 40
    confetti(d, t, w, h, 34, 2026, keep_clear=lambda x, y: math.hypot(x - sx, y - sy) < sr + 12 or y > h - 10)
    # The seal, breathing a little: a gold halo that swells and fades.
    pulse = 0.5 + 0.5 * math.sin(2 * math.pi * t)
    hr = sr + 4 + 5 * pulse
    halo = tuple(int(NIGHT[i] + (CARD_DEEP[i] - NIGHT[i]) * (0.55 - 0.4 * pulse)) for i in range(3))
    d.ellipse([(sx - hr) * DRAW, (sy - hr) * DRAW, (sx + hr) * DRAW, (sy + hr) * DRAW], outline=halo, width=int(1.5 * DRAW))
    s2 = seal.resize((int(sr * 2 * DRAW), int(sr * 2 * DRAW)), Image.LANCZOS)
    im.paste(s2, (int((sx - sr) * DRAW), int((sy - sr) * DRAW)), s2)
    return im.resize((w * SHIP, h * SHIP), Image.LANCZOS)


def foot_frame(t):
    w, h = PW, 56
    im = Image.new('RGB', (w * DRAW, h * DRAW), NIGHT)
    d = ImageDraw.Draw(im)
    confetti(d, t, w, h, 16, 1993, keep_clear=lambda x, y: abs(x - w / 2) < 120 or y < 10)
    return im.resize((w * SHIP, h * SHIP), Image.LANCZOS)


def save_gif(frames, name, colours):
    fw, fh = frames[0].size
    sheet = Image.new('RGB', (fw, fh * 4))
    for k, f in enumerate(frames[::10][:4]):
        sheet.paste(f, (0, fh * k))
    pal = sheet.quantize(colors=colours, method=Image.Quantize.MEDIANCUT)
    q = [f.quantize(palette=pal, dither=Image.Dither.NONE) for f in frames]
    q[0].save(os.path.join(OUT, name + '.gif'), save_all=True, append_images=q[1:], duration=MS, loop=0, optimize=True, disposal=1)
    frames[0].resize((fw // SHIP, fh // SHIP), Image.LANCZOS).save(os.path.join(OUT, name + '.png'), optimize=True)
    print('wrote assets/site/email/' + name + '.gif and .png')


def panel():
    seal = Image.open(SEAL).convert('RGBA')
    save_gif([head_frame(i / FRAMES, seal) for i in range(FRAMES)], 'birthday-head', 96)
    save_gif([foot_frame(i / FRAMES) for i in range(FRAMES)], 'birthday-foot', 48)


if __name__ == '__main__':
    panel()
