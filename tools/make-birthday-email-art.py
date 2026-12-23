#!/usr/bin/env python3
"""tools/make-birthday-email-art.py — draws the birthday email's cake
(lib/email/templates/birthday.php) into assets/site/email/cake.gif, with
cake.png (its last frame) beside it for Outlook, which shows only a GIF's
first frame (docs/emails.md, "Illustrations and the Outlook fallback").

The look is the other email art's (bell.gif, heart.gif): 200x150 on white, a
navy outline, cream fill and one gold accent; it holds still for half a second,
moves for 34 frames of 40ms, then rests on the last frame. Here the candle
lights and gold confetti pops out and settles.

    python3 tools/make-birthday-email-art.py      (needs Pillow)
"""
import math
import os
from PIL import Image, ImageDraw

INK, CREAM, GOLD, WHITE = (17, 24, 39), (253, 245, 225), (243, 180, 22), (255, 255, 255)
GOLD_SOFT = (249, 214, 120)
W, H, S = 200, 150, 4           # drawn at 4x, then reduced: smooth lines in a GIF
OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'assets', 'site', 'email')


def ease(t):
    return 1 - (1 - t) ** 3


def frame(t):
    """t from 0 (still, unlit) to 1 (lit, confetti settled)."""
    im = Image.new('RGB', (W * S, H * S), WHITE)
    d = ImageDraw.Draw(im)
    lw = 3 * S
    s = lambda *v: [x * S for x in v]

    # The cake: a lower tier, an upper tier, icing drips, a plate.
    d.rounded_rectangle(s(52, 88, 148, 126), radius=6 * S, fill=CREAM, outline=INK, width=lw)
    d.rounded_rectangle(s(66, 62, 134, 90), radius=6 * S, fill=CREAM, outline=INK, width=lw)
    for x0 in (67, 89, 111):          # drips on the top tier
        d.arc(s(x0, 56, x0 + 22, 76), 0, 180, fill=INK, width=lw)
    for x0 in (56, 80, 104, 128):     # and on the lower one
        d.arc(s(x0, 82, x0 + 16, 98), 0, 180, fill=INK, width=lw)
    d.line(s(42, 127, 158, 127), fill=INK, width=lw)

    # The candle.
    d.rounded_rectangle(s(96, 40, 104, 63), radius=2 * S, fill=WHITE, outline=INK, width=lw)
    d.line(s(100, 35, 100, 40), fill=INK, width=2 * S)

    # The flame: grows in, flickers a little, then steadies.
    lit = ease(min(1, t / 0.45))
    if lit > 0:
        flick = 1 + (0.12 * math.sin(t * 40) * (1 - t))
        fh, fw = 13 * lit * flick, 5 * lit
        cx, base = 100, 34
        d.ellipse([(cx - fw) * S, (base - fh) * S, (cx + fw) * S, base * S], fill=GOLD)
        d.ellipse([(cx - fw * 0.45) * S, (base - fh * 0.55) * S, (cx + fw * 0.45) * S, base * S], fill=GOLD_SOFT)

    # Confetti: gold dots burst out from the flame and settle where they rest.
    pops = [(-46, -4, 4), (44, -8, 4), (-60, 20, 3), (58, 16, 3), (-30, -14, 3), (32, -16, 3)]
    for i, (dx, dy, r) in enumerate(pops):
        start = 0.3 + i * 0.05
        p = max(0.0, min(1.0, (t - start) / 0.4))
        if p <= 0:
            continue
        e = ease(p)
        x, y = 100 + dx * e, 32 + dy * e
        col = GOLD if i < 2 or p < 1 else GOLD_SOFT
        if i >= 2 and p >= 1:
            continue                   # only two stay, as the bell's dot does
        d.ellipse(s(x - r, y - r, x + r, y + r), fill=col)
    return im.resize((W, H), Image.LANCZOS)


def main():
    frames = [frame(0.0)] + [frame((i + 1) / 34) for i in range(34)] + [frame(1.0)]
    pal = [f.convert('P', palette=Image.ADAPTIVE, colors=64) for f in frames]
    durations = [500] + [40] * 34 + [3200]
    pal[0].save(os.path.join(OUT, 'cake.gif'), save_all=True, append_images=pal[1:], duration=durations, loop=0, optimize=True, disposal=1)
    frames[-1].convert('P', palette=Image.ADAPTIVE, colors=64).save(os.path.join(OUT, 'cake.png'), optimize=True)
    print('wrote assets/site/email/cake.gif and cake.png')


if __name__ == '__main__':
    main()
