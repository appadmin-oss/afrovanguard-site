#!/usr/bin/env python3
"""
tools/fonts/build_africa_serif.py — Africa's letters drawn from Cormorant Garamond's own strokes.

Cormorant Garamond (the site's heading face) has no ɓ ɗ ƙ ƴ ɛ ɔ ǝ ɖ ɣ ʋ and the
rest that Hausa, Fulfulde, Ewe, Twi, Kanuri, Venda and many other African
orthographies need, and no published cut of Cormorant has them. Rather than
fall back to another typeface, this builds each one from glyphs Cormorant
already has, at every weight the site uses, so the letters are Cormorant's:

  * twins it already has under another name: ə ǝ = Cyrillic ә, Ə = Ә,
    ʒ Ʒ = Abkhaz ӡ Ӡ, Ɖ = Đ;
  * mirrors and turns: ɔ Ɔ = c C mirrored, ɛ Ɛ = Cyrillic з З mirrored,
    Ǝ = E mirrored;
  * hooks taken from Cormorant's own f and j: ɓ ɗ ƙ ɦ (f's top), Ɓ Ɗ Ƙ,
    ɖ ɲ Ɲ Ƒ ʃ Ʃ (j's tail), ƴ Ƴ ʋ Ʋ (f's curl on an arm);
  * ɣ Ɣ = v V over Cormorant's ring, ʔ = its question mark without the dot,
    ɑ = d cut to the x-height, ɨ ʉ = i u with Cormorant's hyphen as the bar;
  * ḓ ḽ ṱ Ḓ Ḽ Ṱ = the letter over Cormorant's own circumflex below.

Output: assets/site/fonts/africa/AfricaSerif-<weight>.woff2, holding only these
letters (and the ʼ ŋ Ŋ ƒ that fonts.css sends to the same face), named
"Cormorant Garamond Africa". Cormorant has no Reserved Font Name, so the name
may say Cormorant; the copyright and licence are carried over (OFL 1.1).

Needs Python 3 with fontTools, brotli and skia-pathops:
    pip install fonttools brotli skia-pathops
    python3 tools/fonts/build_africa_serif.py
The sources are the full TTFs in assets/site/fonts/ (dompdf uses them too).
"""
from __future__ import annotations

import os
import sys

import pathops
from fontTools.pens.cu2quPen import Cu2QuPen
from fontTools.pens.recordingPen import DecomposingRecordingPen
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.pens.transformPen import TransformPen
from fontTools.subset import Options, Subsetter
from fontTools.ttLib import TTFont

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
SRC = os.path.join(ROOT, 'assets', 'site', 'fonts')
OUT = os.path.join(SRC, 'africa')
WEIGHTS = ['400', '500', '600', '700', '500-italic']
FAMILY = 'Cormorant Garamond Africa'

BIG = 5000


class Kit:
    """Cormorant's outlines as pathops paths, and the few operations the letters need."""

    def __init__(self, font: TTFont):
        self.f = font
        self.gs = font.getGlyphSet()
        self.cmap = font.getBestCmap()
        self.hmtx = font['hmtx']
        os2 = font['OS/2']
        self.xh = os2.sxHeight
        self.cap = os2.sCapHeight
        self.italic = bool(font['post'].italicAngle)
        # Italic stems lean: run along them by this much x per unit of y.
        import math
        self.slant = math.tan(math.radians(-font['post'].italicAngle)) if self.italic else 0.0

    def name(self, ch: str) -> str:
        return self.cmap[ord(ch)]

    def adv(self, ch: str) -> int:
        return self.hmtx[self.name(ch)][0]

    def path(self, ch: str) -> pathops.Path:
        rec = DecomposingRecordingPen(self.gs)
        self.gs[self.name(ch)].draw(rec)
        p = pathops.Path()
        rec.replay(p.getPen())
        return p.simplify() if False else union([p])

    # ── geometry ──────────────────────────────────────────────────────────
    @staticmethod
    def rect(x0, y0, x1, y1) -> pathops.Path:
        p = pathops.Path()
        p.moveTo(x0, y0); p.lineTo(x1, y0); p.lineTo(x1, y1); p.lineTo(x0, y1); p.close()
        return p

    def lean_rect(self, x0, y0, x1, y1) -> pathops.Path:
        """A rectangle that leans with the italic, so a cut runs along a stem."""
        s = self.slant
        p = pathops.Path()
        p.moveTo(x0 + s * y0, y0); p.lineTo(x1 + s * y0, y0); p.lineTo(x1 + s * y1, y1); p.lineTo(x0 + s * y1, y1); p.close()
        return p

    @staticmethod
    def tf(p: pathops.Path, a=1, b=0, c=0, d=1, e=0, f=0) -> pathops.Path:
        out = pathops.Path()
        p.draw(TransformPen(out.getPen(), (a, b, c, d, e, f)))
        return out

    def shift(self, p, dx=0, dy=0):
        return self.tf(p, 1, 0, 0, 1, dx, dy)

    def mirror(self, p, adv):
        """Left to right, inside the same advance (an italic keeps its lean)."""
        q = self.tf(p, -1, 0, 0, 1, adv, 0)
        if self.slant:
            # mirroring flips the lean; shear it back the other way, twice over.
            q = self.tf(q, 1, 0, 2 * self.slant, 1, -2 * self.slant * self.xh / 2, 0)
        return q

    def spans(self, p: pathops.Path, y: float, h: float = 2) -> list[tuple[float, float]]:
        """The ink across the line at height y, as (left, right) runs."""
        band = pathops.op(p, self.rect(-BIG, y - h / 2, BIG, y + h / 2), pathops.PathOp.INTERSECTION)
        runs = []
        for c in band.contours:
            q = pathops.Path()
            c.draw(q.getPen())
            b = q.bounds
            runs.append((b[0], b[2]))
        return sorted(runs)

    def stem(self, ch: str, y: float, which: int = 0) -> tuple[float, float]:
        return self.spans(self.path(ch), y)[which]


def union(paths) -> pathops.Path:
    out = pathops.Path()
    for p in paths:
        out = pathops.op(out, p, pathops.PathOp.UNION)
    return out


def inter(a, b):
    return pathops.op(a, b, pathops.PathOp.INTERSECTION)


def minus(a, b):
    return pathops.op(a, b, pathops.PathOp.DIFFERENCE)


def bounds(p):
    return p.bounds  # (xmin, ymin, xmax, ymax)


# ── the pieces every hook is made from ──────────────────────────────────────

def f_hook(k: Kit):
    """f's top: its stem from the x-height up, the arch and the ball, without the bar.
    Returns the piece and the stem's (left, right) at the x-height."""
    f = k.path('f')
    sl, sr = k.stem('f', k.xh * 0.5)
    top = inter(f, k.rect(-BIG, k.xh + 40, BIG, BIG))
    return top, (sl, sr)


def j_tail(k: Kit):
    """j's tail: its stem below the baseline and the hook to the left.
    Returns the piece and the stem's (left, right) at half the x-height."""
    j = k.path('j')
    sl, sr = k.stem('j', k.xh * 0.5)
    tail = inter(j, k.rect(-BIG, -BIG, BIG, 30))
    return tail, (sl, sr)


def stem_fill(k: Kit, l, r, y0, y1, l1=None, r1=None):
    """A stem from y0 to y1, l..r wide at y0 and l1..r1 at y1 (leaning in italic):
    it tapers from one stem's width to the other's, so the join shows no step."""
    l1 = l if l1 is None or abs(l1 - l) < 4 else l1
    r1 = r if r1 is None or abs(r1 - r) < 4 else r1
    s = k.slant
    p = pathops.Path()
    p.moveTo(l + s * y0, y0); p.lineTo(r + s * y0, y0); p.lineTo(r1 + s * y1, y1); p.lineTo(l1 + s * y1, y1); p.close()
    return p


def hook_top(k: Kit, base: str, which: int, top_y: float, right=True, cut_y=None):
    """`base` with the stem `which` (0 = first from the left) rising into f's hook.
    The stem is cut below its serif, filled up to where the hook starts, and
    the hook is placed so its stem lands on the letter's (mirrored for a left hook)."""
    p = k.path(base)
    y_mid = (cut_y if cut_y is not None else top_y) * 0.55
    bl, br = k.stem(base, y_mid, which)
    hook, (hl, hr) = f_hook(k)
    hb = bounds(hook)
    if not right:
        hook = k.mirror(hook, k.adv('f'))
        hl, hr = k.adv('f') - hr, k.adv('f') - hl
        hb = bounds(hook)
    # Lift the hook so its top sits at top_y, and slide its stem onto the letter's.
    dy = top_y - hb[3]
    sx = k.slant * dy
    hook = k.shift(hook, (bl + br) / 2 - (hl + hr) / 2 - sx, dy)
    # Width: keep the letter's own stem, narrow or widen the hook's to it.
    cut = cut_y if cut_y is not None else (bounds(hook)[1] + 40)
    # Take the letter's stem top (and its serif) off above the cut.
    # The serif reaches further on the hook's far side than on its own.
    sw = br - bl
    if base.isupper():
        # A capital's top bar (B, D) or arm (K) leaves the stem on the right: keep it.
        padl, padr = sw * 2.6, (sw * 1.7 if right else sw * 0.05)
    else:
        padl, padr = (sw * 2.6, sw * 1.4) if right else (sw * 1.4, sw * 2.6)
    p = minus(p, k.lean_rect(bl - padl, cut, br + padr, BIG))
    # The hook's own stem, where the joint meets it.
    hy = bounds(hook)[1] + 60
    hs = k.spans(hook, hy)
    h0, h1 = (hs[0] if hs else (bl, br))
    h0, h1 = h0 - k.slant * hy, h1 - k.slant * hy
    joint = stem_fill(k, bl, br, cut - 20, hy, h0, h1)
    parts = [p, hook, joint]
    if base.isupper():
        # A capital's stem is wider than f's: keep its full width up to the top,
        # or the bowl's counter leaks out through the gap (B, D).
        parts.append(k.lean_rect(bl, cut - 20, br + 6, top_y - 2))
    return union(parts)


def tail_bottom(k: Kit, base: str, which: int, right: bool, bottom: float = None, cut_y: float = None):
    """`base` with stem `which` running below the baseline into j's tail
    (curling left, or right when mirrored). Its foot serif is taken off first."""
    p = k.path(base)
    bl, br = k.stem(base, k.xh * 0.45, which)
    tail, (tl, tr) = j_tail(k)
    if right:
        tail = k.mirror(tail, k.adv('j'))
        tl, tr = k.adv('j') - tr, k.adv('j') - tl
    tail = k.shift(tail, (bl + br) / 2 - (tl + tr) / 2)
    # The foot serif: measured, not guessed. Its run along the baseline is the
    # one under the stem; the cut takes that run whole, up to where the stem is
    # plain again. d's bowl meets its stem on the left, so never past it there.
    sw = br - bl
    if cut_y is None:
        cut_y = 22 if base == 'd' else (48 if base.isupper() else 40)
    foot = [r for r in k.spans(p, 3) if r[0] <= (bl + br) / 2 + k.slant * 3 <= r[1]]
    f0, f1 = foot[0] if foot else (bl - sw, br + sw)
    if base == 'd':
        f0 = max(f0, bl - sw * 0.4)
    p = minus(p, k.lean_rect(f0 - 3 - k.slant * 3, -BIG, f1 + 3 - k.slant * 3, cut_y))
    ts = k.spans(tail, -10)
    t0, t1 = (ts[0] if ts else (bl, br))
    t0, t1 = t0 + k.slant * 10, t1 + k.slant * 10
    joint = stem_fill(k, t0, t1, -10, cut_y + 30, bl, br)
    return union([p, tail, joint])


def vspans(k: Kit, p: pathops.Path, x: float, w: float = 2) -> list[tuple[float, float]]:
    """The ink down the line at x, as (bottom, top) runs."""
    band = inter(p, k.rect(x - w / 2, -BIG, x + w / 2, BIG))
    return sorted((bounds(c)[1], bounds(c)[3]) for c in _contours(band))


def arm_hook(k: Kit, base: str, top_y: float, scale: float = 1.0):
    """ƴ Ƴ: y Y whose right arm, its serif taken off, runs on into r's flag:
    the stroke that leaves r's stem and ends in a drop, pointing right."""
    p = k.path(base)
    # The right arm, just below its serif.
    y_c = top_y - (top_y * 0.16)
    arm = k.spans(p, y_c)[-1]
    sw = arm[1] - arm[0]
    # Off with everything of the right arm above y_c (its serif goes both ways).
    p = minus(p, k.rect(arm[0] - 3 * max(sw, 20), y_c, BIG, BIG))
    # r's flag: r right of its stem, above half the x-height.
    r = k.path('r')
    rl, rr = k.stem('r', k.xh * 0.4)
    flag = inter(r, k.lean_rect(rr + 1 - k.slant * k.xh * 0.4, k.xh * 0.45, BIG, BIG))
    flag = k.tf(flag, scale, 0, 0, scale, 0, 0)
    fb = bounds(flag)
    fy = vspans(k, flag, fb[0] + 3)
    fy0 = fy[0][0] if fy else fb[1]
    # Its root onto the arm's cut end, a touch inside so they join.
    flag = k.shift(flag, arm[0] - fb[0] + sw * 0.3, y_c - 6 - fy0)
    fb = bounds(flag)
    # Join: the arm carried on up along its own slope to the flag's root.
    a2 = k.spans(p, y_c - 40)[-1]
    dx = ((arm[0] + arm[1]) - (a2[0] + a2[1])) / 2 / 40  # x per unit of y
    y1 = y_c + 26
    joint = pathops.Path()
    pen = joint.getPen()
    pen.moveTo((arm[0], y_c - 2)); pen.lineTo((arm[1] + 2, y_c - 2))
    pen.lineTo((arm[1] + 2 + dx * (y1 - y_c), y1)); pen.lineTo((arm[0] + dx * (y1 - y_c), y1)); pen.closePath()
    return union([p, flag, joint])


def half_join(k: Kit, left: str, right: str):
    """ʋ Ʋ: the left half of u U (stem and bowl down to the lowest point) and the
    right half of o O (rising from the lowest point and bending back in at the top)."""
    a, b = k.path(left), k.path(right)
    ab, bb = bounds(a), bounds(b)
    ra = k.spans(a, ab[1] + 4)[0]
    rb = k.spans(b, bb[1] + 4)[0]
    ca, cb = (ra[0] + ra[1]) / 2, (rb[0] + rb[1]) / 2
    s = k.slant
    lh = inter(a, k.rect(-BIG, -BIG, BIG, BIG) if False else k.lean_rect(-BIG, -BIG, ca - s * ab[1], BIG))
    rh = inter(b, k.lean_rect(cb - s * bb[1], -BIG, BIG, BIG))
    rh = k.shift(rh, ca - cb, ab[1] - bb[1])
    return union([lh, rh]), int(round(k.adv(right) - cb + ca))


def letters(k: Kit) -> dict[str, tuple[pathops.Path, int]]:
    """codepoint char -> (outline, advance)."""
    xh, cap = k.xh, k.cap
    asc = bounds(k.path('b'))[3]
    out: dict[str, tuple[pathops.Path, int]] = {}

    def same(ch, src):
        out[ch] = (k.path(src), k.adv(src))

    # Twins under another name.
    same('ə', 'ә'); same('ǝ', 'ә'); same('Ə', 'Ә')
    same('ʒ', 'ӡ'); same('Ʒ', 'Ӡ'); same('Ɖ', 'Đ')
    # Mirrors.
    for dst, src in (('ɔ', 'c'), ('Ɔ', 'C'), ('ɛ', 'з'), ('Ɛ', 'З'), ('Ǝ', 'E')):
        out[dst] = (k.mirror(k.path(src), k.adv(src)), k.adv(src))
    # Hooks on top: f's arch on the stem.
    out['ɓ'] = (hook_top(k, 'b', 0, asc, right=True, cut_y=xh + 60), k.adv('b') + 30)
    out['ɗ'] = (hook_top(k, 'd', 1, asc, right=True, cut_y=xh + 60), k.adv('d') + 25)
    out['ƙ'] = (hook_top(k, 'k', 0, asc, right=True, cut_y=xh + 60), k.adv('k'))
    out['ɦ'] = (hook_top(k, 'h', 0, asc, right=True, cut_y=xh + 60), k.adv('h'))
    out['Ɓ'] = (hook_top(k, 'B', 0, cap, right=False, cut_y=cap - 150), k.adv('B'))
    out['Ɗ'] = (hook_top(k, 'D', 0, cap, right=False, cut_y=cap - 150), k.adv('D'))
    # Tails below: j's tail on the stem.
    out['ɖ'] = (tail_bottom(k, 'd', 1, right=True), k.adv('d') + 40)
    out['ɲ'] = (tail_bottom(k, 'n', 0, right=False), k.adv('n'))
    out['Ɲ'] = (tail_bottom(k, 'N', 0, right=False), k.adv('N'))
    out['Ƒ'] = (tail_bottom(k, 'F', 0, right=False), k.adv('F'))
    # ʃ: f's top and j's tail on one stem; Ʃ is the capital esh, Cormorant's Σ-like form from ʃ is not used.
    hook, (hl, hr) = f_hook(k)
    tail, (tl, tr) = j_tail(k)
    tail = k.shift(tail, (hl + hr) / 2 - (tl + tr) / 2)
    hb = bounds(hook)
    esh = union([hook, tail, stem_fill(k, hl, hr, 0, hb[1] + 60)])
    out['ʃ'] = (esh, k.adv('f'))
    # Arm hooks.
    # The flag's drop sits at the x-height (cap height): any next letter meets
    # it there, so the advance clears it.
    for dst, src, top, sc in (('ƴ', 'y', xh, 1.0), ('Ƴ', 'Y', cap, 1.25), ('Ƙ', 'K', cap, 1.25)):
        g = arm_hook(k, src, top, sc)
        out[dst] = (g, max(k.adv(src), int(bounds(g)[2] + 28)))
    # Rings: ɣ Ɣ = v V with Cormorant's ring hanging below the point.
    for dst, src in (('ɣ', 'v'), ('Ɣ', 'V')):
        v = k.path(src)
        ring = k.path('\u02da')
        rb, vb = bounds(ring), bounds(v)
        scale = 1.0 if dst == 'ɣ' else 1.25
        ring = k.tf(ring, scale, 0, 0, scale, 0, 0)
        rb = bounds(ring)
        point = k.spans(v, vb[1] + 25)
        px = (point[0][0] + point[-1][1]) / 2
        ring = k.shift(ring, px - (rb[0] + rb[2]) / 2, vb[1] + 20 - rb[3])
        out[dst] = (union([v, ring]), k.adv(src))
    # ʔ: the question mark without its dot.
    q = k.path('?')
    qb = bounds(q)
    runs = sorted((c for c in _contours(q)), key=lambda c: bounds(c)[1])
    hook = union(runs[1:]) if len(runs) > 1 else q
    # ...and its stem carried down to the baseline, as the glottal stop stands.
    hy0 = bounds(hook)[1]
    sl, sr = k.spans(hook, hy0 + 12)[0]
    # as heavy as l's stem, centred on the tail
    ll, lr = k.stem('l', k.xh * 0.5)
    half = max(sr - sl, (lr - ll) * 0.9) / 2
    sl, sr = (sl + sr) / 2 - half, (sl + sr) / 2 + half
    out['ʔ'] = (union([hook, k.lean_rect(sl - k.slant * (hy0 + 12), 0, sr - k.slant * (hy0 + 12), hy0 + 30)]), k.adv('?'))
    # ɑ: d, its stem cut at the x-height.
    d = k.path('d')
    dl, dr = k.stem('d', xh * 0.5, 1)
    out['ɑ'] = (minus(d, k.lean_rect(dl - 120, xh + 8, dr + 120, BIG)), k.adv('d'))
    # ɨ ʉ: Cormorant's hyphen as the bar.
    hy = k.path('-')
    hb = bounds(hy)
    for dst, src in (('ɨ', 'ı'), ('ʉ', 'u')):
        g = k.path(src)
        gb = bounds(g)
        w = (gb[2] - gb[0]) + 60
        bar = k.tf(hy, w / (hb[2] - hb[0]), 0, 0, 0.85, 0, 0)
        bb = bounds(bar)
        bar = k.shift(bar, gb[0] - 30 - bb[0] + k.slant * xh * 0.5, xh * 0.5 - (bb[1] + bb[3]) / 2)
        out[dst] = (union([g, bar]), k.adv(src))
    # ɍ Ɍ (Kanuri) and ɵ Ɵ (Igbo): the same bar through the stem or the bowl.
    for dst, src, y, mode in (('ɍ', 'r', xh * 0.45, 'stem'), ('Ɍ', 'R', cap * 0.3, 'stem'),
                              ('ɵ', 'o', xh * 0.5, 'bowl'), ('Ɵ', 'O', cap * 0.5, 'bowl')):
        g = k.path(src)
        gb = bounds(g)
        if mode == 'stem':
            sl, sr = k.stem(src, y)
            x0, x1 = sl - 75, sr + 75
        else:
            x0, x1 = gb[0] + 15, gb[2] - 15
        bar = k.tf(hy, (x1 - x0) / (hb[2] - hb[0]), 0, 0, 0.85, 0, 0)
        bb = bounds(bar)
        bar = k.shift(bar, x0 - bb[0] + k.slant * y, y - (bb[1] + bb[3]) / 2)
        out[dst] = (union([g, bar]), k.adv(src))
    # ʋ Ʋ: u U whose right stem curls over at the top (f's curl, turned inward).
    out['ʋ'] = half_join(k, 'u', 'o')
    out['Ʋ'] = half_join(k, 'U', 'O')
    # The circumflex below, as Venda writes ḓ ḽ ṋ ṱ.
    acc = k.path('\u032d')
    ab = bounds(acc)
    for dst, src in (('ḓ', 'd'), ('ḽ', 'l'), ('ṱ', 't'), ('Ḓ', 'D'), ('Ḽ', 'L'), ('Ṱ', 'T')):
        g = k.path(src)
        gb = bounds(g)
        # Under the stem for l and t, under the middle for the rest.
        if src in 'lt':
            sl, sr = k.stem(src, xh * 0.3)
            cx = (sl + sr) / 2
        elif src == 'd':
            sl, sr = k.stem('d', xh * 0.5, 0)
            cx = (gb[0] + gb[2]) / 2
        else:
            cx = (gb[0] + gb[2]) / 2
        a = k.shift(acc, cx - (ab[0] + ab[2]) / 2, 0)
        out[dst] = (union([g, a]), k.adv(src))
    return out


def clean(p: pathops.Path):
    """The outline as a recording, tidied where pieces were joined: a line within
    two units of vertical or horizontal is made exactly so, a point in the middle
    of a straight run is dropped, and a contour too small to see is removed.
    pathops winds outer contours anticlockwise; the caller reverses them, as
    TrueType wants clockwise."""
    from fontTools.pens.recordingPen import RecordingPen
    rec = RecordingPen()
    p.draw(rec)
    contours, cur = [], None
    for op, args in rec.value:
        if op == 'moveTo':
            cur = [('L', [], tuple(args[0]))]  # (kind, offcurves, oncurve)
            contours.append(cur)
        elif op == 'lineTo':
            cur.append(('L', [], tuple(args[0])))
        elif op == 'qCurveTo':
            cur.append(('Q', [tuple(a) for a in args[:-1]], tuple(args[-1])))
        elif op == 'curveTo':
            cur.append(('C', [tuple(a) for a in args[:-1]], tuple(args[-1])))
    out = RecordingPen()
    for c in contours:
        # The moveTo point is reached again by the closing segment: drop a closing
        # line that only returns to it, and treat the contour as a ring.
        if len(c) > 1 and c[-1][0] == 'L' and c[-1][2] == c[0][2]:
            c.pop()
        pts = [q for s_ in c for q in s_[1] + [s_[2]]]
        xs = [x for x, _ in pts]; ys = [y for _, y in pts]
        if max(xs) - min(xs) < 4 and max(ys) - min(ys) < 4:
            continue
        n = len(c)
        # Square up lines; the segment's kind is the way it arrives at its point.
        ring = [list(s_) for s_ in c]
        for i in range(n):
            if ring[i][0] != 'L':
                continue
            (x0, y0), (x1, y1) = ring[i - 1][2], ring[i][2]
            if abs(x1 - x0) <= 2 and abs(y1 - y0) > 30:
                ring[i][2] = (x0, y1)
            elif abs(y1 - y0) <= 2 and abs(x1 - x0) > 30:
                ring[i][2] = (x1, y0)
        # Drop the point between two lines that run straight on.
        changed = True
        while changed and len(ring) > 3:
            changed = False
            for i in range(len(ring)):
                j = (i + 1) % len(ring)
                if ring[i][0] != 'L' or ring[j][0] != 'L':
                    continue
                (x0, y0), (x1, y1), (x2, y2) = ring[i - 1][2], ring[i][2], ring[j][2]
                ln = max(((x2 - x0) ** 2 + (y2 - y0) ** 2) ** 0.5, 1e-6)
                along = (x1 - x0) * (x2 - x0) + (y1 - y0) * (y2 - y0)
                if abs((x1 - x0) * (y2 - y0) - (y1 - y0) * (x2 - x0)) / ln < 0.6 and 0 <= along <= ln * ln:
                    del ring[i]; changed = True; break
        start = ring[-1][2]
        out.moveTo(start)
        for kind, offs, pt in ring:
            if kind == 'L':
                out.lineTo(pt)
            elif kind == 'Q':
                out.qCurveTo(*offs, pt)
            else:
                out.curveTo(*offs, pt)
        out.closePath()
    return out


# Combining marks the face carries, so a tone or dot written after one of its
# letters (ɛ́ ɔ̀ Ɛ̃ ẹ̩) is drawn by the same font, sitting where it should: a mark
# drawn by another face cannot be placed on this one's letter.
MARKS = [0x300, 0x301, 0x302, 0x303, 0x304, 0x306, 0x307, 0x308, 0x30B, 0x30C, 0x30F,
         0x323, 0x324, 0x327, 0x329, 0x32D, 0x331]

# The Latin letter each built one takes its mark heights from (Cormorant's own
# anchors), moved to the built letter's centre.
MODEL = {
    'ɔ': 'o', 'ɛ': 'e', 'ə': 'e', 'ǝ': 'e', 'ɑ': 'a', 'ɣ': 'v', 'ɨ': 'dotlessi', 'ʉ': 'u',
    'ʋ': 'u', 'ɓ': 'b', 'ɗ': 'd', 'ƙ': 'k', 'ɦ': 'h', 'ɖ': 'd', 'ɲ': 'n', 'ʃ': 'f',
    'ʒ': 'z', 'ƴ': 'y', 'ʔ': 'question', 'ɍ': 'r', 'ɵ': 'o', 'ḓ': 'd', 'ḽ': 'l', 'ṱ': 't',
    'Ɔ': 'O', 'Ɛ': 'E', 'Ə': 'O', 'Ǝ': 'E', 'Ɣ': 'V', 'Ʋ': 'U', 'Ɓ': 'B', 'Ɗ': 'D',
    'Ɖ': 'D', 'Ɲ': 'N', 'Ƒ': 'F', 'Ʒ': 'Z', 'Ƴ': 'Y', 'Ƙ': 'K', 'Ɍ': 'R', 'Ɵ': 'O',
    'Ḓ': 'D', 'Ḽ': 'L', 'Ṱ': 'T',
}


def add_line_below(font: TTFont, k: 'Kit') -> list[str]:
    """U+0329, the vertical line below (Yoruba ẹ̩ in older spelling): a short
    upright stroke as wide as Cormorant's dot below is, hanging where it hangs,
    and placed by the same anchor."""
    cmap = font.getBestCmap()
    if 0x329 in cmap:
        return []
    dot = k.path('\u0323')
    db = bounds(dot)
    w = (db[2] - db[0]) * 0.42
    cx = (db[0] + db[2]) / 2
    line = k.lean_rect(cx - w / 2, db[1] - (db[3] - db[1]) * 1.4, cx + w / 2, db[3])
    pen = TTGlyphPen(None)
    clean(union([line])).replay(Cu2QuPen(pen, 1.0, reverse_direction=True))
    g = pen.glyph()
    font['glyf']['uni0329'] = g
    g.recalcBounds(font['glyf'])
    font['hmtx']['uni0329'] = (font['hmtx'][cmap[0x323]][0], g.xMin)
    for t in font['cmap'].tables:
        if t.isUnicode():
            t.cmap[0x329] = 'uni0329'
    # Same class and anchor as the dot below.
    for st in _markbase(font):
        if cmap[0x323] in st.MarkCoverage.glyphs:
            i = st.MarkCoverage.glyphs.index(cmap[0x323])
            st.MarkCoverage.glyphs.append('uni0329')
            st.MarkArray.MarkRecord.append(st.MarkArray.MarkRecord[i])
            st.MarkArray.MarkCount += 1
    return ['uni0329']


def _markbase(font: TTFont):
    for lk in font['GPOS'].table.LookupList.Lookup:
        for st in lk.SubTable:
            if lk.LookupType == 9:
                st = st.ExtSubTable
            if st.LookupType == 4:
                yield st


def add_anchors(font: TTFont, made: dict):
    """Give each built letter the mark anchors of its model letter, moved across
    by the difference between the two letters' centres, so marks sit over (and
    under) the built letter as they sit over the model."""
    import copy
    cmap = font.getBestCmap()
    glyf = font['glyf']

    def centre(name):
        g = glyf[name]
        g.recalcBounds(glyf)
        return (g.xMin + g.xMax) / 2 if hasattr(g, 'xMin') else font['hmtx'][name][0] / 2

    for st in _markbase(font):
        bases = dict(zip(st.BaseCoverage.glyphs, st.BaseArray.BaseRecord))
        for ch in made:
            model = MODEL.get(ch)
            if model is None or model not in bases:
                continue
            name = cmap[ord(ch)]
            rec = copy.deepcopy(bases[model])
            dx = centre(name) - centre(model)
            for a in rec.BaseAnchor:
                if a is not None:
                    a.XCoordinate = int(round(a.XCoordinate + dx))
            bases[name] = rec
        names = sorted(bases, key=font.getGlyphID)
        st.BaseCoverage.glyphs = names
        st.BaseArray.BaseRecord = [bases[n] for n in names]
        st.BaseArray.BaseCount = len(names)
        pairs = sorted(zip(st.MarkCoverage.glyphs, st.MarkArray.MarkRecord), key=lambda p: font.getGlyphID(p[0]))
        st.MarkCoverage.glyphs = [p[0] for p in pairs]
        st.MarkArray.MarkRecord = [p[1] for p in pairs]


def _contours(p):
    for c in p.contours:
        q = pathops.Path()
        c.draw(q.getPen())
        yield q


def build(weight: str) -> str:
    src = os.path.join(SRC, f'CormorantGaramond-{weight}.ttf')
    font = TTFont(src)
    k = Kit(font)
    made = letters(k)

    glyf = font['glyf']
    order = list(font.getGlyphOrder())
    cmap_tables = [t for t in font['cmap'].tables if t.isUnicode()]
    edge = -40 if k.italic else 12  # an italic leans over its neighbours by design
    for ch, (p, adv) in made.items():
        # A hook that reaches past the letter's edge gets room, so it never
        # touches the letter before or after it.
        p = union([p])
        x0, _, x1, _ = bounds(p)
        if x0 < edge:
            p = k.shift(p, edge - x0)
            adv += edge - x0
            x1 += edge - x0
        # On the right a hook may overhang a little, no more: a hook that reaches
        # well over the next letter lands on its ascender (ɗ over k reads "dƙ").
        if not k.italic and x1 > adv + 30:
            adv = x1 - 30
        name = 'uni%04X' % ord(ch)
        pen = TTGlyphPen(None)
        clean(p).replay(Cu2QuPen(pen, 1.0, reverse_direction=True))
        g = pen.glyph()
        if name not in glyf.glyphs:
            order.append(name)
        glyf[name] = g
        g.recalcBounds(glyf)
        font['hmtx'][name] = (int(round(adv)), g.xMin if hasattr(g, 'xMin') else 0)
        for t in cmap_tables:
            if t.format in (4,) and ord(ch) > 0xFFFF:
                continue
            t.cmap[ord(ch)] = name
    order += add_line_below(font, k)
    font.setGlyphOrder(order)
    font['maxp'].numGlyphs = len(order)
    add_anchors(font, made)

    keep = list(made.keys()) + ['ʼ', 'ŋ', 'Ŋ', 'ƒ', 'ṋ', 'Ṋ'] + [chr(c) for c in MARKS]
    opts = Options()
    opts.layout_features = ['*']
    opts.hinting = False
    opts.flavor = 'woff2'
    opts.name_IDs = ['*']
    opts.notdef_outline = True
    sub = Subsetter(opts)
    sub.populate(unicodes=[ord(c) for c in keep if ord(c) in font.getBestCmap()])
    sub.subset(font)
    _rename(font, weight)
    os.makedirs(OUT, exist_ok=True)
    dst = os.path.join(OUT, f'AfricaSerif-{weight}.woff2')
    font.flavor = 'woff2'
    font.save(dst)
    return dst


def _rename(font: TTFont, weight: str):
    style = 'Italic' if 'italic' in weight else 'Regular'
    w = weight.split('-')[0]
    full = f'{FAMILY} {w}' + (' Italic' if style == 'Italic' else '')
    ps = f'CormorantGaramondAfrica-{w}' + ('Italic' if style == 'Italic' else '')
    name = font['name']
    for rec in list(name.names):
        if rec.nameID in (1, 16):
            rec.string = FAMILY
        elif rec.nameID in (2, 17):
            rec.string = style
        elif rec.nameID == 3:
            rec.string = f'{ps};afrovanguard'
        elif rec.nameID == 4:
            rec.string = full
        elif rec.nameID == 6:
            rec.string = ps
        elif rec.nameID == 5:
            rec.string = str(rec.toUnicode()) + '; Africa letters added by Afrovanguard'
    name.setName('Cormorant Garamond with letters for African languages built from its own outlines by Afrovanguard (tools/fonts/build_africa_serif.py).', 10, 3, 1, 0x409)


if __name__ == '__main__':
    for w in (sys.argv[1:] or WEIGHTS):
        print(build(w))
