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
    ring = pathops.Path(path)
    ring.stroke(inset * 2, pathops.LineCap.BUTT_CAP, pathops.LineJoin.ROUND_JOIN, 4)
    ring.convertConicsToQuads()
    out = pathops.op(path, ring, pathops.PathOp.DIFFERENCE, fix_winding=True)
    out.convertConicsToQuads()
    pen = TTGlyphPen(None)
    out.draw(Cu2QuPen(TransformPen(pen, (1, 0, 0, 1 / squash, 0, 0)), 1.0, reverse_direction=False))
    return pen.glyph()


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
    done = []
    for ch in RULER:
        if ord(ch) not in C.cmap:
            raise SystemExit(f'{weight}: Cormorant has no {ch} to replace; run build_cormorant.py first')
        glyph, adv, (mx, fy) = fit(G, C, ch)
        glyph = thin(glyph, C.f, inset, squash)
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
    print(f'  {weight}: stems Cormorant {m["C"][0]:.0f} / Gentium {m["G"][0]:.0f}, hairlines {m["C"][1]:.0f} / {m["G"][1]:.0f}; inset {inset:.1f}, squash {squash:.2f}')
    return done


def main() -> None:
    import build_cormorant as B
    africa = B.africa_range()
    for w in WEIGHTS:
        done = adapt(w)
        path = os.path.join(FONTS, f'CormorantGaramond-{w}.ttf')
        feats = ['*']
        afr = B.subset(path, africa, 'woff2', feats)
        B.note(afr, B.AFRICA_FAMILY, w)
        credit(afr)
        afr.save(os.path.join(FONTS, 'africa', f'AfricaSerif-{w}.woff2'))
        print(w, 'from Gentium', WEIGHTS[w] + ':', ''.join(done))


if __name__ == '__main__':
    main()
