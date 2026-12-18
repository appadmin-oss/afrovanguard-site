#!/usr/bin/env python3
"""
tools/fonts/africa_from_gentium.py — the African letters in the site's Cormorant
Garamond, adapted from Gentium Book Plus (SIL, OFL 1.1, no Reserved Font Name).

Cormorant Garamond has no ɓ ɗ ƙ ƴ ɛ ɣ ʋ ʒ and the rest that Hausa, Fulfulde, Ewe,
Twi, Kanuri and Venda need. Gentium was designed for exactly these letters. This
tool takes Gentium's own outline for each one and fits it into Cormorant:

  * a base letter both fonts have is the ruler (ɓ is measured against b, Ƙ against K):
    Gentium's base letter is mapped onto Cormorant's, sideways by its width and
    upright zone by zone (descender, x-height, ascender or cap height), and the
    African letter goes through the same mapping;
  * so ɓ gets Cormorant's b's height, width and side bearing, with Gentium's hook;
  * Gentium Regular is the source for Cormorant 400 and 500, Bold for 600 and 700,
    Italic for 500 italic;
  * the anchors that place accents (ɛ́, ɔ̀ in Twi and Yoruba) are Gentium's, moved
    by the same mapping, so marks still sit on the letter.

Letters that are Cormorant's own letters turned or with a mark (Ɔ ɔ Ǝ ǝ Ḓ ḓ Ḽ ḽ Ṱ ṱ)
stay as Cormorant draws them.

    python3 tools/fonts/africa_from_gentium.py
reads   assets/site/fonts/CormorantGaramond-<w>.ttf and tools/fonts/src/GentiumBookPlus-*.ttf
writes  the same .ttf, and africa/AfricaSerif-<w>.woff2 (the browser's Africa subset).
Needs fontTools and brotli. Licence of the result: OFL 1.1 (fonts/licenses/).
"""
from __future__ import annotations

import os
import sys

import pathops
from fontTools.pens.basePen import BasePen
from fontTools.pens.boundsPen import BoundsPen
from fontTools.pens.cu2quPen import Cu2QuPen
from fontTools.pens.recordingPen import DecomposingRecordingPen
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.ttLib import TTFont

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..'))
FONTS = os.path.join(ROOT, 'assets', 'site', 'fonts')
SRC = os.path.join(HERE, 'src')
sys.path.insert(0, HERE)

# Cormorant weight -> Gentium source.
WEIGHTS = {'400': 'Regular', '500': 'Regular', '600': 'Bold', '700': 'Bold', '500-italic': 'Italic'}

# African letter -> the base letter both fonts share, used as the ruler.
RULER = {
    'ɓ': 'b', 'Ɓ': 'B', 'ɗ': 'd', 'Ɗ': 'D', 'ɖ': 'd', 'Ɖ': 'D', 'ƙ': 'k', 'Ƙ': 'K',
    'ƴ': 'y', 'Ƴ': 'Y', 'ɛ': 'e', 'Ɛ': 'E', 'ɣ': 'y', 'Ɣ': 'Y', 'ɲ': 'n', 'Ɲ': 'N',
    'ʋ': 'u', 'Ʋ': 'U', 'ʒ': 'z', 'Ʒ': 'Z', 'ʃ': 'f', 'ʔ': '?', 'ɦ': 'h', 'Ɍ': 'R',
    'ɍ': 'r', 'Ƒ': 'F', 'Ɵ': 'O', 'ɵ': 'o',
}
# Combining marks that name the two anchor classes: above and below.
MARK_ABOVE, MARK_BELOW = 0x0301, 0x0323


class Face:
    def __init__(self, font: TTFont):
        self.f = font
        self.cmap = font.getBestCmap()
        self.gs = font.getGlyphSet()

    def name(self, ch: str) -> str:
        return self.cmap[ord(ch)]

    def bounds(self, ch: str):
        p = BoundsPen(self.gs)
        self.gs[self.name(ch)].draw(p)
        return p.bounds

    def zones(self):
        """Descender, x-height, cap height and ascender, measured on the letters themselves."""
        return {'desc': self.bounds('p')[1], 'xh': self.bounds('x')[3], 'cap': self.bounds('H')[3], 'asc': self.bounds('b')[3]}


def piecewise(gz, cz, upper: bool):
    """Upright mapping, zone by zone, so a letter keeps Cormorant's x-height, cap height and ascender."""
    mid_g, mid_c = (gz['cap'], cz['cap']) if upper else (gz['xh'], cz['xh'])
    def f(y):
        if y < 0:
            return y * cz['desc'] / gz['desc']
        if y <= mid_g:
            return y * mid_c / mid_g
        top_g = max(gz['asc'], mid_g + 1)
        return mid_c + (y - mid_g) * (cz['asc'] - mid_c) / (top_g - mid_g)
    return f


def fit(G: Face, C: Face, ch: str, ruler: str | None = None):
    """Gentium's outline of `ch`, mapped into Cormorant by its ruler letter. Returns (glyph, advance, mapper)."""
    base = ruler or RULER[ch]
    gb, cb = G.bounds(base), C.bounds(base)
    sx = (cb[2] - cb[0]) / (gb[2] - gb[0])
    fy = piecewise(G.zones(), C.zones(), ch.isupper() or base.isupper())
    gname, cname = G.name(base), C.name(base)
    # Side bearings follow the ruler: Gentium's left edge of the base lands on Cormorant's.
    ox_g, ox_c = gb[0], cb[0]
    mapx = lambda x: ox_c + (x - ox_g) * sx
    rec = DecomposingRecordingPen(G.gs)
    G.gs[G.name(ch)].draw(rec)
    pen = TTGlyphPen(None)
    for op, pts in rec.value:
        getattr(pen, op)(*[(round(mapx(x)), round(fy(y))) for x, y in pts])
    g_adv = G.f['hmtx'][G.name(ch)][0]
    # Advance: Gentium's right side bearing, scaled, after the new right edge.
    adv = round(C.f['hmtx'][cname][0] * g_adv / G.f['hmtx'][gname][0])
    return pen.glyph(), adv, (mapx, fy)


# ── Weight and contrast ───────────────────────────────────────────────────────
# Gentium Book is a sturdy text face; Cormorant is light with hairline horizontals.
# Fitted as they are, Gentium's letters stand out bold. Each weight is measured on
# the fonts themselves: the vertical stem of l and the bar of e (the thinnest
# horizontal both faces share), in Cormorant and in Gentium's l and e fitted the
# same way, so no part of a letter is thinned below Cormorant's own hairline. The outline is then thinned in two
# directions: squashed upright by `squash`, inset by `inset` on every side, and
# stretched back, so stems lose (stemG - stemC) and hairlines (hairG - hairC).

class _Flat(BasePen):
    def __init__(self, gs=None):
        super().__init__(gs)
        self.polys, self.cur = [], []

    def _moveTo(self, p): self.cur = [p]
    def _lineTo(self, p): self.cur.append(p)

    def _qCurveToOne(self, p1, p2):
        p0 = self.cur[-1]
        for i in range(1, 13):
            t = i / 12
            self.cur.append(((1 - t) ** 2 * p0[0] + 2 * (1 - t) * t * p1[0] + t * t * p2[0],
                             (1 - t) ** 2 * p0[1] + 2 * (1 - t) * t * p1[1] + t * t * p2[1]))

    def _curveToOne(self, p1, p2, p3):
        p0 = self.cur[-1]
        for i in range(1, 13):
            t = i / 12; m = 1 - t
            self.cur.append((m ** 3 * p0[0] + 3 * m * m * t * p1[0] + 3 * m * t * t * p2[0] + t ** 3 * p3[0],
                             m ** 3 * p0[1] + 3 * m * m * t * p1[1] + 3 * m * t * t * p2[1] + t ** 3 * p3[1]))

    def _closePath(self):
        self.polys.append(self.cur); self.cur = []
    _endPath = _closePath


def _runs(polys, y):
    """Widths of the ink runs a horizontal line at y crosses."""
    xs = []
    for poly in polys:
        for i in range(len(poly)):
            (x1, y1), (x2, y2) = poly[i], poly[(i + 1) % len(poly)]
            if (y1 <= y < y2) or (y2 <= y < y1):
                xs.append(x1 + (y - y1) * (x2 - x1) / (y2 - y1))
    xs.sort()
    return [xs[i + 1] - xs[i] for i in range(0, len(xs) - 1, 2)]


def _polys(glyph, font):
    f = _Flat()
    glyph.draw(f, font['glyf'])
    return f.polys


def _polys_gs(gs, name):
    f = _Flat(gs)
    gs[name].draw(f)
    return f.polys


def strokes(C: 'Face', G: 'Face'):
    """(stem, hairline) of Cormorant and of Gentium fitted into it."""
    xh = C.zones()['xh']
    out = {}
    for who in ('C', 'G'):
        if who == 'C':
            l, o = _polys_gs(C.gs, C.name('l')), _polys_gs(C.gs, C.name('e'))
        else:
            l = _polys(fit(G, C, 'l', ruler='l')[0], C.f)
            o = _polys(fit(G, C, 'e', ruler='e')[0], C.f)
        pts = [pt for poly in o for pt in poly]
        cx = (min(x for x, _ in pts) + max(x for x, _ in pts)) / 2
        stem = min(_runs(l, xh * 0.78))
        hair = min(_runs([[(y, x) for x, y in p] for p in o], cx))
        out[who] = (stem, hair)
    return out


def thinning(C: 'Face', G: 'Face'):
    m = strokes(C, G)
    d_stem = max(0.0, m['G'][0] - m['C'][0])
    d_hair = max(0.0, m['G'][1] - m['C'][1])
    inset = d_stem / 2
    squash = (d_stem / d_hair) if d_hair > 0 and d_stem > 0 else 1.0
    return inset, max(0.25, min(1.0, squash)), m


def _pieces(path, least: float) -> list:
    """The separate pieces of ink bigger than `least` (outer contours; holes are left out)."""
    cs = [c for c in path.contours if abs(c.area) > least]
    if not cs:
        return []
    outer = max(cs, key=lambda c: abs(c.area)).clockwise
    return [c for c in cs if c.clockwise == outer]


def _grow(path, r: float, out: bool = True):
    """The outline moved outwards (or inwards) by r, corners rounded."""
    ring = pathops.Path(path)
    ring.stroke(r * 2, pathops.LineCap.ROUND_CAP, pathops.LineJoin.ROUND_JOIN, 4)
    ring.convertConicsToQuads()
    return pathops.op(path, ring, pathops.PathOp.UNION if out else pathops.PathOp.DIFFERENCE, fix_winding=True)


def _rejoin(before, after, reach: float):
    """Join again what thinning cut apart, with a smooth fillet.

    Gentium's k arm meets its stem only at the point of its "<", so thinning pulls
    it off. Closing the thinned letter (grow by `reach`, shrink by the same) fills
    the gap with a smooth bracket, like the one where Cormorant's own k arm meets
    its stem. The bracket is kept only where two pieces meet, so nothing else changes.
    """
    least = 400.0  # a 20-unit dot; smaller pieces are slivers of the outline maths
    if reach < 2 or len(_pieces(after, least)) <= len(_pieces(before, least)):
        return after
    try:
        return _bracket(after, reach, least)
    except pathops.PathOpsError:
        return after  # left in pieces; calibrate()'s floor then refuses this much thinning


def _bracket(after, reach: float, least: float):
    near = [_grow(pathops.Path(c), reach) for c in _pieces(after, least)]
    zone = pathops.Path()
    for i in range(len(near)):
        for j in range(i + 1, len(near)):
            zone = pathops.op(zone, pathops.op(near[i], near[j], pathops.PathOp.INTERSECTION, fix_winding=True),
                              pathops.PathOp.UNION, fix_winding=True)
    for _ in range(2):
        closed = _grow(_grow(after, reach), reach, out=False)
        after = pathops.op(after, pathops.op(closed, zone, pathops.PathOp.INTERSECTION, fix_winding=True),
                           pathops.PathOp.UNION, fix_winding=True)
    # Trim spurs at the bracket's edge: in the joint only, shrink and regrow by an eighth of the reach.
    trim = reach / 8
    opened = _grow(_grow(after, trim, out=False), trim)
    outside = pathops.op(after, zone, pathops.PathOp.DIFFERENCE, fix_winding=True)
    inside = pathops.op(opened, zone, pathops.PathOp.INTERSECTION, fix_winding=True)
    return pathops.op(outside, inside, pathops.PathOp.UNION, fix_winding=True)


def thin(glyph, font, inset: float, squash: float):
    """Inset the outline by `inset` sideways and inset/squash upright (see above)."""
    if inset <= 0 or not glyph.numberOfContours:
        return glyph
    from fontTools.pens.recordingPen import RecordingPen
    from fontTools.pens.transformPen import TransformPen
    rec = RecordingPen()
    glyph.draw(rec, font['glyf'])
    path = pathops.Path()
    rec.replay(TransformPen(path.getPen(), (1, 0, 0, squash, 0, 0)))
    path.simplify(fix_winding=True)
    out = None
    for nudge in (1.0, 1.003, 0.997, 1.01):  # the outline maths sometimes fails on one exact width
        ring = pathops.Path(path)
        ring.stroke(inset * 2 * nudge, pathops.LineCap.BUTT_CAP, pathops.LineJoin.ROUND_JOIN, 4)
        ring.convertConicsToQuads()
        try:
            out = pathops.op(path, ring, pathops.PathOp.DIFFERENCE, fix_winding=True)
            break
        except pathops.PathOpsError:
            continue
    if out is None:
        return glyph  # left as it was; calibrate() then sees it still heavy and the floor holds
    out = _rejoin(path, out, inset * 3)
    out.convertConicsToQuads()
    pen = TTGlyphPen(None)
    out.draw(Cu2QuPen(TransformPen(pen, (1, 0, 0, 1 / squash, 0, 0)), 1.0, reverse_direction=False))
    return pen.glyph()


def weight(polys) -> float:
    """Mean stroke thickness of a letter: twice its ink area over its outline length."""
    import math
    area = sum(sum(p[i][0] * p[(i + 1) % len(p)][1] - p[(i + 1) % len(p)][0] * p[i][1] for i in range(len(p))) for p in polys) / 2
    length = sum(sum(math.dist(p[i], p[(i + 1) % len(p)]) for i in range(len(p))) for p in polys)
    return 2 * abs(area) / length if length else 0.0


SIDEWAYS = 8.0  # stretch upright 8x before insetting: the inset then takes almost nothing off horizontals


def calibrate(G: 'Face', C: 'Face', ch: str, glyph, inset: float, squash: float, hair: float) -> list:
    """How strongly to thin one letter, so it weighs what Gentium's design asks for in Cormorant.

    Target: Cormorant's base letter, times Gentium's own ratio of this letter to that base
    (Gentium draws ʒ about a tenth heavier than z, Ʒ a little lighter than Z). The stem and bar
    measured on l and e set the shape of the thinning (how much more comes off the
    horizontals); this sets its amount, letter by letter, because Gentium's d, n or U are
    heavier than its l.

    Floor: no stroke may end thinner than Cormorant's own hairline. Cormorant's D is all
    contrast and Gentium's is even, so matching the ink alone would eat Gentium's thin
    joins away until Ɗ fell apart. A stroke is too thin if eroding the result by another
    half hairline splits or removes a part that Gentium's own letter keeps; then the thinning backs off until none does.
    """
    base = RULER[ch]
    ratio = weight(_polys(glyph, C.f)) / weight(_polys(fit(G, C, base, ruler=base)[0], C.f))
    target = weight(_polys_gs(C.gs, C.name(base))) * ratio

    def parts(g) -> int:  # parts bigger than a hairline dot; slivers the outline maths leaves do not count
        if g.numberOfContours <= 0:
            return 0
        area = lambda p: abs(sum(p[i][0] * p[(i + 1) % len(p)][1] - p[(i + 1) % len(p)][0] * p[i][1] for i in range(len(p)))) / 2
        return sum(1 for p in _polys(g, C.f) if area(p) > 2 * hair * hair)

    def heavy(g) -> bool:
        return (weight(_polys(g, C.f)) if g.numberOfContours else 0.0) > target

    def amount(g, d: float, sq: float) -> float:
        """The most of `d` (stepped down from what the weight asks) that keeps the floor."""
        lo, hi = 0.0, 4.0
        for _ in range(18):
            k = (lo + hi) / 2
            lo, hi = (k, hi) if heavy(thin(g, C.f, d * k, sq)) else (lo, k)
        k = (lo + hi) / 2
        g0 = thin(g, C.f, 0.01, sq)
        whole, narrow = parts(g0), parts(thin(g0, C.f, hair / 2, 1.0))  # Gentium's own narrow necks are allowed
        while k > 0.05:
            t = thin(g, C.f, d * k, sq)
            if parts(t) == whole and parts(thin(t, C.f, hair / 2, 1.0)) <= max(whole, narrow):
                return k
            k *= 0.92
        return 0.0

    steps = []
    k = amount(glyph, inset, squash)
    if k:
        steps.append((inset * k, squash))
        glyph = thin(glyph, C.f, inset * k, squash)
    # Second pass, sideways only: when the hairlines reach the floor while the letter is
    # still heavy, the weight left is in its upright strokes (Cormorant's D has heavy sides
    # and hairline top and bottom; Gentium's is even), so only those are thinned further.
    if heavy(glyph):
        k = amount(glyph, inset, SIDEWAYS)
        if k:
            steps.append((inset * k, SIDEWAYS))
    return steps

def anchors(font: TTFont, glyph: str):
    """{'above': (x, y), 'below': (x, y)} for `glyph`, from the mark-to-base lookups."""
    out = {}
    cmap = font.getBestCmap()
    want = {cmap.get(MARK_ABOVE): 'above', cmap.get(MARK_BELOW): 'below'}
    for lk in font['GPOS'].table.LookupList.Lookup:
        if lk.LookupType not in (4, 9):
            continue
        for st in lk.SubTable:
            if lk.LookupType == 9:
                if st.ExtensionLookupType != 4:
                    continue
                st = st.ExtSubTable
            marks = st.MarkCoverage.glyphs
            bases = st.BaseCoverage.glyphs
            if glyph not in bases:
                continue
            rec = st.BaseArray.BaseRecord[bases.index(glyph)]
            for mi, m in enumerate(marks):
                if m in want and want[m] not in out:
                    cls = st.MarkArray.MarkRecord[mi].Class
                    a = rec.BaseAnchor[cls]
                    if a is not None:
                        out[want[m]] = (a.XCoordinate, a.YCoordinate)
    return out


def set_anchors(font: TTFont, glyph: str, new: dict) -> int:
    cmap = font.getBestCmap()
    want = {cmap.get(MARK_ABOVE): 'above', cmap.get(MARK_BELOW): 'below'}
    n = 0
    for lk in font['GPOS'].table.LookupList.Lookup:
        if lk.LookupType not in (4, 9):
            continue
        for st in lk.SubTable:
            if lk.LookupType == 9:
                if st.ExtensionLookupType != 4:
                    continue
                st = st.ExtSubTable
            if glyph not in st.BaseCoverage.glyphs:
                continue
            rec = st.BaseArray.BaseRecord[st.BaseCoverage.glyphs.index(glyph)]
            classes = {st.MarkArray.MarkRecord[i].Class: want[m] for i, m in enumerate(st.MarkCoverage.glyphs) if m in want}
            for cls, side in classes.items():
                a = rec.BaseAnchor[cls]
                if a is not None and side in new:
                    a.XCoordinate, a.YCoordinate = new[side]
                    n += 1
    return n


GENTIUM = ('African letters ' + ' '.join(RULER) + ' adapted from Gentium Book Plus, '
           'Copyright (c) 2003-2022 SIL International (software.sil.org/gentium), SIL Open Font License 1.1')


def credit(font: TTFont) -> None:
    """Name SIL in the copyright line of every file that carries these outlines (OFL 1.1, condition 2)."""
    name = font['name']
    for rec in list(name.names):
        if rec.nameID == 0 and 'Gentium' not in rec.toUnicode():
            rec.string = rec.toUnicode() + '. ' + GENTIUM


def adapt(weight: str) -> list[str]:
    path = os.path.join(FONTS, f'CormorantGaramond-{weight}.ttf')
    C = Face(TTFont(path))
    G = Face(TTFont(os.path.join(SRC, f'GentiumBookPlus-{WEIGHTS[weight]}.ttf')))
    inset, squash, m = thinning(C, G)
    amount = {}
    done = []
    for ch in RULER:
        if ord(ch) not in C.cmap:
            raise SystemExit(f'{weight}: Cormorant has no {ch} to replace; run build_cormorant.py first')
        glyph, adv, (mx, fy) = fit(G, C, ch)
        amount[ch] = calibrate(G, C, ch, glyph, inset, squash, m['C'][1])
        for d, sq in amount[ch]:
            glyph = thin(glyph, C.f, d, sq)
        name = C.name(ch)
        C.f['glyf'][name] = glyph
        glyph.recalcBounds(C.f['glyf'])
        C.f['hmtx'][name] = (adv, glyph.xMin if glyph.numberOfContours else 0)
        ga = anchors(G.f, G.name(ch))
        moved = {k: (round(mx(x)), round(fy(y))) for k, (x, y) in ga.items()}
        if not moved:  # Gentium names no anchor: centre over the letter, at Cormorant's ruler height
            ca = anchors(C.f, C.name(RULER[ch]))
            moved = {k: ((glyph.xMin + glyph.xMax) // 2, y) for k, (x, y) in ca.items()}
        set_anchors(C.f, name, moved)
        done.append(ch)
    credit(C.f)
    C.f.save(path)
    print(f'  {weight}: stems Cormorant {m["C"][0]:.0f} / Gentium {m["G"][0]:.0f}, hairlines {m["C"][1]:.0f} / {m["G"][1]:.0f}; inset {inset:.1f}, squash {squash:.2f}; thinned sideways again: {''.join(c for c, st in amount.items() if len(st) > 1) or 'none'}')
    return done


weight_of = weight  # verify() takes a parameter named weight
MEDIAN_OFF, WORST_HEAVY = 0.05, 0.25


def verify(weight: str) -> list[str]:
    """Measure the finished letters: each against its Cormorant base, compared with Gentium's
    own letter against its base. The build stops if the set drifts heavy or light, or any
    one letter is far heavier than Gentium's design."""
    import statistics
    C = Face(TTFont(os.path.join(FONTS, f'CormorantGaramond-{weight}.ttf')))
    G = Face(TTFont(os.path.join(SRC, f'GentiumBookPlus-{WEIGHTS[weight]}.ttf')))
    off = {}
    for ch, base in RULER.items():
        want = weight_of(_polys(fit(G, C, ch)[0], C.f)) / weight_of(_polys(fit(G, C, base, ruler=base)[0], C.f))
        got = weight_of(_polys_gs(C.gs, C.name(ch))) / weight_of(_polys_gs(C.gs, C.name(base)))
        off[ch] = got / want - 1
    med = statistics.median(off.values())
    bad = [f'{weight}: the letters are {med:+.0%} off Gentium\'s weight against Cormorant (allowed ±{MEDIAN_OFF:.0%})'] if abs(med) > MEDIAN_OFF else []
    bad += [f'{weight}: {ch} is {d:+.0%} heavier than Gentium draws it (allowed {WORST_HEAVY:+.0%})' for ch, d in off.items() if d > WORST_HEAVY]
    return bad


def main() -> None:
    import build_cormorant as B
    africa = B.africa_range()
    bad = []
    for w in WEIGHTS:
        done = adapt(w)
        path = os.path.join(FONTS, f'CormorantGaramond-{w}.ttf')
        feats = ['*']
        afr = B.subset(path, africa, 'woff2', feats)
        B.note(afr, B.AFRICA_FAMILY, w)
        credit(afr)
        afr.save(os.path.join(FONTS, 'africa', f'AfricaSerif-{w}.woff2'))
        print(w, 'from Gentium', WEIGHTS[w] + ':', ''.join(done))
        bad += verify(w)
    if bad:
        raise SystemExit('Weight check failed:\n  ' + '\n  '.join(bad))


if __name__ == '__main__':
    main()
