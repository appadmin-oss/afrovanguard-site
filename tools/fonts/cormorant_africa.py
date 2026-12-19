"""Add the letters African languages need to Cormorant's own master sources.

    python3 tools/fonts/cormorant_africa.py SRC_DIR OUT_DIR

SRC_DIR holds Cormorant.glyphs and Cormorant-Italic.glyphs from
github.com/CatharsisFonts/Cormorant (sources/). Each new letter is made in
both masters (Light, Bold) from the designer's own strokes, by editing their
points (tools/fonts/strokes.py), so every weight between interpolates as his
letters do. OUT_DIR receives the two edited sources; build_from_sources.py
compiles them with fontmake.
"""
from __future__ import annotations

import math
import os
import sys

import glyphsLib
from glyphsLib.classes import GSAnchor, GSComponent, GSGlyph, GSLayer

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import strokes as S  # noqa: E402


class Master:
    def __init__(self, font, master):
        self.font, self.m, self.id = font, master, master.id
        self.xh = float(master.xHeight)
        self.cap = float(master.capHeight)
        self.asc = float(master.ascender)
        ang = float(master.italicAngle or 0)
        self.slant = math.tan(math.radians(ang)) if ang else 0.0

    def layer(self, name):
        g = self.font.glyphs[name]
        assert g is not None, name
        return g.layers[self.id]

    def paths(self, name):
        return [S.from_gs(p) for p in self.layer(name).paths]

    def width(self, name):
        return float(self.layer(name).width)

    def anchors(self, name):
        return {a.name: (float(a.position.x), float(a.position.y)) for a in self.layer(name).anchors}

    def tallest(self, name):
        ps = self.paths(name)
        return max(ps, key=lambda p: S.bounds(p)[3])

    def flat(self, name, tf=(1, 0, 0, 1, 0, 0)):
        """Every outline of `name`, components drawn out in place."""
        l = self.layer(name)
        out = [S.transform(p, *tf) for p in self.paths(name)]
        for c in l.components:
            a, b, cc, d, e, f = [float(v) for v in c.transform]
            # compose: first the component's own transform, then the parent's
            A, B, C, D, E, F = tf
            comb = (A * a + C * b, B * a + D * b, A * cc + C * d, B * cc + D * d,
                    A * e + C * f + E, B * e + D * f + F)
            out += self.flat(c.name, comb)
        return out

    def has(self, name):
        return self.font.glyphs[name] is not None

    def leftmost(self, name):
        return min(self.paths(name), key=lambda p: S.bounds(p)[0])

    def centre(self, nodes, y):
        l, r = S.stem_at(nodes, y)
        return (l + r) / 2


def put(font, name, uni, build):
    """Create glyph `name` (U+uni) with one layer per master from build(M) ->
    (paths, components, width, anchors)."""
    if font.glyphs[name] is not None:
        del font.glyphs[name]
    g = GSGlyph(name)
    g.unicodes = ['%04X' % uni] if uni else []
    if name.endswith('comb'):
        g.category, g.subCategory = 'Mark', 'Nonspacing'

    font.glyphs.append(g)
    made = []
    results = [build(Master(font, m)) for m in font.masters]
    # points that do nothing in every master go (the same ones, so they still interpolate)
    if all(len(r[0]) == len(results[0][0]) for r in results):
        for i in range(len(results[0][0])):
            if not all(S.compatible(results[0][0][i], r[0][i]) for r in results):
                continue
            drop = set.intersection(*(S.redundant(r[0][i]) for r in results))
            for r in results:
                r[0][i] = [nd for j, nd in enumerate(r[0][i]) if j not in drop]
    for m, (paths, comps, width, anchors) in zip(font.masters, results):
        layer = GSLayer()
        layer.layerId = m.id
        layer.associatedMasterId = m.id
        layer.width = round(width)
        for p in paths:
            layer.paths.append(S.to_gs(p))
        for cname, (dx, dy) in comps:
            c = GSComponent(cname)
            c.position = (round(dx), round(dy))
            layer.components.append(c)
        for an, (ax, ay) in anchors.items():
            a = GSAnchor()
            a.name = an
            a.position = (round(ax), round(ay))
            layer.anchors.append(a)
        g.layers.append(layer)
        made.append(paths)
    # Both masters must have the same structure, or the weights cannot interpolate.
    for a, b in zip(made[0], made[1]):
        assert S.compatible(a, b), f'{name}: masters differ ({len(a)} vs {len(b)} nodes)'
    assert len(made[0]) == len(made[1]), f'{name}: path count differs'
    return g


# ── recipes ──────────────────────────────────────────────────────────────────

def align(M, lower, upper, yl, yh):
    """Move `upper` sideways so its stem, carried along the slant, continues
    `lower`'s: the two meet as one stroke."""
    return S.shift(upper, S.upright_centre(lower, yl, M.slant) - S.upright_centre(upper, yh, M.slant))


def hook_top(base: str, pick_stem=None, cap=False):
    """`base` whose ascender stem rises into f's arch and ball: the stem stroke
    below, f's own stroke above, the edges tapering between the two."""
    def build(M):
        paths = M.paths(base)
        stem = pick_stem(M, base) if pick_stem else M.tallest(base)
        fm = M.tallest('f')
        if cap:   # a capital's hook: a little smaller, its ball clear of K's upper arm
            ft = S.bounds(fm)[3]
            fcx = sum(S.stem_at(fm, S.pick(fm, M.xh * 0.5))) / 2
            fm = S.transform(fm, 0.72, 0, 0, 0.72, fcx * 0.28, ft * 0.28)
            fm = S.shift(fm, 0, M.cap * 1.17 - S.bounds(fm)[3])
        # Begin the new stroke above where the bowl, arch or arms meet the stem,
        # so they still overlap it (and above a bowl drawn in the same path, italic b).
        sl, sr = S.stem_at(stem, S.pick(stem, M.xh * 0.3))
        y_ref = S.pick(stem, M.xh * 0.3)
        lu, ru = sl - M.slant * y_ref, sr - M.slant * y_ref
        attach = 0.0
        for p in paths:
            if p == stem:
                continue
            for x, y, k, _ in p:
                if k != 'offcurve' and lu - 15 <= x - M.slant * y <= ru + 15:
                    attach = max(attach, y)
        attach = min(attach, M.xh * 1.05)
        yl = S.pick(stem, max(M.xh * 0.5, attach + 25), lo=max(M.xh * 0.4, attach + 10))
        # f's own stroke from above the stub where its crossbar joins
        stub = M.xh + (S.bounds(fm)[3] - S.bounds(M.tallest('f'))[3])
        yh = S.pick(fm, stub + 55, lo=max(yl + 50, stub + 35))
        fm = S.shift(fm, S.upright_centre(stem, yl, M.slant) - S.upright_centre(fm, yh, M.slant) + 0)
        new = S.splice(stem, fm, yl, yh)
        out = [new if p == stem else p for p in paths]
        # the hook may overhang the next letter a little, as Cormorant's own f does
        width = max(M.width(base), S.bounds(new)[2] - 30)
        return out, [], width, M.anchors(base)
    return build


def tail_bottom(base: str, choose, curl_right=False):
    """`base` whose stem runs below the baseline into j's tail (curling left,
    or right when mirrored), the edges tapering from j's stem to the letter's."""
    def build(M):
        paths = M.paths(base)
        stem = choose(M, base)
        j = M.paths('jdotless')[0]
        if curl_right:
            jy = S.pick(j, M.xh * 0.3)
            j = S.mirror(j, (sum(S.stem_at(j, jy)) / 2), M.slant, jy)
        yl = S.pick(j, M.xh * 0.15)
        yh = S.pick(stem, M.xh * 0.5, lo=yl + 50)
        j = S.shift(j, S.upright_centre(stem, yh, M.slant) - S.upright_centre(j, yl, M.slant))
        new = S.splice(j, stem, yl, yh)
        out = [new if p == stem else p for p in paths]
        return out, [], M.width(base), M.anchors(base)
    return build


def esh(M):
    """ʃ: f's arch on top, j's tail below, one stroke."""
    fm = M.tallest('f')
    j = M.paths('jdotless')[0]
    yl = S.pick(j, M.xh * 0.3)
    yh = S.pick(fm, M.xh * 0.7, lo=yl + 50)
    j = S.shift(j, S.upright_centre(fm, yh, M.slant) - S.upright_centre(j, yl, M.slant))
    new = S.splice(j, fm, yl, yh)
    return [new], [], M.width('f'), {}


def garamond(M, name):
    """The shape Cormorant Garamond shows for `name` (its instances swap in
    the .ss02 forms of A C G R a e g schwa germandbls)."""
    return name + '.ss02' if M.has(name + '.ss02') else name


def mirrored(src, ref='xh'):
    """`src` turned left to right (ɔ from c, ɛ from з, Ǝ from E). In italic the
    mirror is sheared back so the letter leans forward like its neighbours."""
    def build(M):
        name = garamond(M, src)
        w = M.width(name)
        y0 = (M.xh if ref == 'xh' else M.cap) / 2
        axis = w / 2 + M.slant * y0
        paths = [S.mirror(p, axis, M.slant, y0) for p in M.flat(name)]
        anchors = {k: (2 * axis - x + 2 * M.slant * (y - y0), y) for k, (x, y) in M.anchors(name).items()}
        return paths, [], w, anchors
    return build


def component(src):
    """A letter that is another glyph unchanged (Ɖ is Đ, ǝ is ə, ʒ is ӡ)."""
    def build(M):
        name = garamond(M, src)
        return [], [(name, (0, 0))], M.width(name), M.anchors(name)
    return build


def with_mark_below(base, mark='circumflexbelowcomb'):
    """base + a mark below, joined on their anchors: ḓ ḽ ṱ Ḓ Ḽ Ṱ."""
    def build(M):
        ba, ma = M.anchors(base), M.anchors(mark)
        bx, by = ba.get('bottom', (M.width(base) / 2, 0))
        mx, my = ma['_bottom']
        # sit the mark's top where the designer's dot below has its top
        da = M.anchors('dotbelowcomb')
        dtop = max(S.bounds(p)[3] for p in M.flat('dotbelowcomb')) - da['_bottom'][1]
        mtop = max(S.bounds(p)[3] for p in M.flat(mark)) - my
        dy = dtop - mtop
        return [], [(base, (0, 0)), (mark, (bx - mx - M.slant * -dy, by - my + dy))], M.width(base), ba
    return build


def line_below(M):
    """U+0329, the Yoruba syllabic line: a plain stroke where the designer's
    dot below sits, as tall as two dots and a little narrower than one,
    leaning with the italic."""
    dot = M.flat('dotbelowcomb')
    da = M.anchors('dotbelowcomb')
    ax, ay = da['_bottom']
    x0, y0, x1, y1 = (min(S.bounds(p)[0] for p in dot), min(S.bounds(p)[1] for p in dot),
                      max(S.bounds(p)[2] for p in dot), max(S.bounds(p)[3] for p in dot))
    w, h = (x1 - x0) * 0.42, (y1 - y0) * 2.1
    cx = (x0 + x1) / 2 - M.slant * (y0 + y1) / 2          # dot centre, upright
    line = S.stem_box(cx - w / 2, cx + w / 2, y1 - h, y1, M.slant,
                      winding_like=dot[0])
    return [line], [], M.width('dotbelowcomb'), {'_bottom': (ax, ay), 'bottom': (ax + M.slant * (y1 - h - y0), da['bottom'][1] - (h - (y1 - y0)))}


def with_bar(base, barsrc, at=None):
    """ɍ Ɍ: the letter with the designer's own stroke bar (from ɨ, Ɨ) laid
    through its stem at the bar's height."""
    def build(M):
        name = garamond(M, base)
        paths = M.flat(name)
        bar = M.paths(barsrc)[0]
        bx0, by0, bx1, by1 = S.bounds(bar)
        y = (by0 + by1) / 2
        if at:   # below a capital's bowl, where the stem stands alone
            bar = S.shift(bar, 0, M.cap * at - y)
            bx0, by0, bx1, by1 = S.bounds(bar)
            y = M.cap * at
        stem = min((p for p in paths if len(S.crossings(p, y)) == 2), key=lambda p: S.bounds(p)[0])
        l, r = S.stem_at(stem, y)
        bar = S.shift(bar, (l + r) / 2 - (bx0 + bx1) / 2 - M.slant * 0)
        return paths + [bar], [], M.width(name), M.anchors(name)
    return build


def glottal(M):
    """ʔ: the question mark's own stroke, its stem carried down to the
    baseline by l's stem and foot serif."""
    q = M.paths('question')[0]
    l = M.tallest('I')
    qb = S.bounds(q)[1]
    yh = S.pick(q, qb + 80, lo=qb + 40)
    yl = S.pick(l, yh - 90, hi=yh - 50)
    l = S.shift(l, S.upright_centre(q, yh, M.slant) - S.upright_centre(l, yl, M.slant))
    return [S.splice(l, q, yl, yh)], [], M.width('question'), {}


def stems(M, paths, h):
    """Paths drawn as one upright stroke: narrow and nearly full height."""
    return [p for p in paths if S.bounds(p)[3] - S.bounds(p)[1] > 0.8 * h
            and S.bounds(p)[2] - S.bounds(p)[0] < 0.6 * h]


def n_left_hook(M):
    """Ɲ: N whose thin left stem runs down into the tail the designer drew
    for Ŋ (moved from the right stem to the left)."""
    N = M.flat('N')
    tail = min(M.flat('Eng'), key=lambda p: S.bounds(p)[1])   # the stroke below the baseline
    assert S.bounds(tail)[1] < -50
    st = sorted(stems(M, N, M.cap), key=lambda p: S.bounds(p)[0] - M.slant * S.bounds(p)[1])
    left, right = st[0], st[-1]
    tt = S.bounds(tail)[3]
    yl = S.pick(tail, tt - 25, hi=tt - 8)
    tail = S.shift(tail, S.upright_centre(left, M.cap / 2, M.slant) - S.upright_centre(right, M.cap / 2, M.slant))
    yh = S.pick(left, M.cap * 0.12, lo=M.cap * 0.08)   # above the foot serif
    new = S.splice(tail, left, yl, yh)
    return [new if p == left else p for p in N], [], M.width('N'), M.anchors('N')


def cap_hook_left(base):
    """Ɓ Ɗ: the stem rises above the capital into f's hook turned to the
    left; the top-left serif is taken back to the stem edge, point by point,
    and the hook stroke laid over the stem as the designer lays his strokes."""
    def build(M):
        paths = M.flat(base)
        outer = max(paths, key=lambda p: abs(S.area(p)))
        y = M.cap * 0.7
        xs = sorted(S._at(S._pts(S.segments(p)[i]), t)[0] for p in paths for i, _, _, t in S.crossings(p, y))
        lu, ru = xs[0] - M.slant * y, xs[1] - M.slant * y          # stem edges, upright
        trimmed = []
        for x, yy, k, sm in outer:
            if yy > M.cap * 0.5 and x - M.slant * yy < lu - 0.5:
                x = lu + M.slant * yy
            trimmed.append((x, yy, k, sm))
        fm = M.tallest('f')
        fy = S.pick(fm, M.xh * 0.5)
        fm = S.mirror(fm, sum(S.stem_at(fm, fy)) / 2, M.slant, fy)
        yl = M.cap * 0.78
        yh = S.pick(fm, M.cap * 0.86, lo=yl + 25)
        fm = S.shift(fm, (lu + ru) / 2 - S.upright_centre(fm, yh, M.slant))
        box = S.stem_box(lu, ru, M.cap * 0.45, yl + 1, M.slant, winding_like=fm)
        hook = S.splice(box, fm, yl, yh)
        out = [trimmed if p is outer else p for p in paths] + [hook]
        # the hook overhangs the left; give it the side bearing the stem had
        lsb = min(S.bounds(p)[0] - M.slant * S.bounds(p)[1] for p in paths)
        dx = max(0.0, lsb - min(S.bounds(hook)[0] - M.slant * y_ for y_ in (S.bounds(hook)[3],)))
        out = [S.shift(p, dx) for p in out]
        anchors = {k: (x + dx, y_) for k, (x, y_) in M.anchors(base).items()}
        return out, [], M.width(base) + dx, anchors
    return build


def _xat(p, c):
    return S._at(S._pts(S.segments(p)[c[0]]), c[3])[0]


def arm_hook(base, cap=False):
    """ƴ Ƴ: the right arm runs on into f's arch and ball, the f stroke turned
    to the arm's own angle so the arm, not a stem, carries the hook."""
    def build(M):
        paths = M.flat(base)
        h = M.cap if cap else M.xh
        probe = h * 0.8
        arm = max((p for p in paths if S.crossings(p, probe)),
                  key=lambda p: max(_xat(p, c) for c in S.crossings(p, probe)))
        y1, y2 = h * 0.5, h * 0.72
        c1, c2 = sum(S.stem_at(arm, y1, 'last')) / 2, sum(S.stem_at(arm, y2, 'last')) / 2
        k = (c2 - c1) / (y2 - y1)
        fm = M.tallest('f')
        fy = S.pick(fm, M.xh * 0.5)
        fc = sum(S.stem_at(fm, fy)) / 2
        jf = S.pick(fm, M.xh + 110, lo=M.xh + 60)          # f's stem between crossbar and arch
        ang = -(math.atan(k) - math.atan(M.slant))
        # an arm is lighter than a stem: the hook is drawn smaller, about its join
        sc = 0.82 if cap else 0.7
        fm = S.transform(fm, sc, 0, 0, sc, fc * (1 - sc), jf * (1 - sc))
        fr = S.rotate(fm, ang, fc, fy)
        top = h * (1.04 if cap else 1.1)
        dy = top - S.bounds(fr)[3]
        fr = S.shift(fr, 0, dy)
        yh = fy + (jf - fy) * math.cos(ang) + dy
        yl = yh - h * 0.2     # a long taper: the arm bends into the hook, no notch
        cl = sum(S.stem_at(arm, yl, 'last')) / 2
        ch = sum(S.stem_at(fr, yh, 'first')) / 2   # the stem, left of the turned ball
        fr = S.shift(fr, cl + k * (yh - yl) - ch)
        new = S.splice(arm, fr, yl, yh, which_lower='last', which_upper='first')
        out = [new if p == arm else p for p in paths]
        right = max(S.bounds(p)[2] for p in out)
        return out, [], max(M.width(base), right + 20), M.anchors(base)
    return build


def gamma(base, cap=False):
    """ɣ Ɣ: v whose point runs down into a teardrop loop, the loop being the
    designer's o, drawn to a point at the top and its strokes kept light
    enough that the counter stays open in bold."""
    def build(M):
        paths = M.flat(base)
        h = M.cap if cap else M.xh
        ons = [(x, y) for p in paths for x, y, k, _ in p if k != 'offcurve']
        vx, vy = min(ons, key=lambda q: q[1])
        o = sorted(M.flat('o'), key=lambda p: -abs(S.area(p)))
        outer, inner = o[0], o[1]
        ox0, oy0, ox1, oy1 = S.bounds(outer)
        ix0, iy0, ix1, iy1 = S.bounds(inner)
        ow, oh, iw, ih = ox1 - ox0, oy1 - oy0, ix1 - ix0, iy1 - iy0
        W, H = M.xh * 0.4, M.xh * 0.56
        if cap:
            W, H = M.xh * 0.56, M.xh * 0.78
        ocx, ocy = (ox0 + ox1) / 2, (oy0 + oy1) / 2
        top = vy + M.xh * 0.12   # the point runs up into the v's join
        cy = top - H / 2
        cx = vx - M.slant * (vy - cy)
        def tear(q, top_y):
            """Draw o's bowl to a point at the top, the round bottom kept:
            the loop narrows into the v's point instead of hanging from it."""
            out = []
            for x, y, k, sm in q:
                if y > cy:
                    t = min(1.0, (y - cy) / max(1.0, top_y - cy))
                    f = 1 - 0.82 * math.sin(t * math.pi / 2) ** 1.6
                    x = cx + (x - cx) * f
                out.append((x, y, k, sm))
            return out
        def fit(p, w, hh, pw, ph):
            sx, sy = w / pw, hh / ph
            q = tear(S.transform(p, sx, 0, 0, sy, cx - sx * ocx, cy - sy * ocy), cy + H / 2)
            # italic: the loop leans as the letters do
            return S.transform(q, 1, 0, M.slant, 1, -M.slant * cy, 0) if M.slant else q
        # o's strokes made lighter, not as heavy as o's, so the loop keeps an
        # open counter in every weight (a full-weight stroke fills it in bold)
        tw = min((ow - iw) * max(W / ow, 0.6), W * 0.45)
        th = min((oh - ih) * max(H / oh, 0.6), H * 0.3)
        loop = [fit(outer, W, H, ow, oh), fit(inner, W - tw, H - th, iw, ih)]
        return paths + loop, [], M.width(base), M.anchors(base)
    return build


def v_hook(cap=False, frac=0.06):
    """ʋ Ʋ: u's stem and the left half of its bowl, continued round the
    right by ɔ's stroke, whose top turns back to the left as the hook."""
    def build(M):
        base = 'U' if cap else 'u'
        src = 'C' if cap else 'c'
        U = M.flat(base)
        left = min(U, key=lambda p: S.bounds(p)[0])
        oo = mirrored(src, 'cap' if cap else 'xh')(M)[0][0]
        def low(p):
            ons = [(x, y) for x, y, k, _ in p if k != 'offcurve']
            return min(ons, key=lambda q: q[1])
        ux, _ = low(left)
        ox, _ = low(oo)
        oo = S.shift(oo, ux - ox)
        h = M.cap if cap else M.xh
        # the hook must not reach back to the stem and close the letter
        half = M.width(base) / 2
        def ux_(pts, side):
            xs = [x - M.slant * y for x, y, k, _ in pts if k != 'offcurve' and y > h * 0.55]
            if side == 'max':   # the left stem only (U is drawn as one path)
                return max(x for x in xs if x < half)
            return min(xs)
        stem_right = ux_(left, 'max')
        more = max(0.0, stem_right + h * 0.12 - ux_(oo, 'min')) if cap else 0.0
        oo = S.shift(oo, more)
        cut = ux + M.xh * frac   # just past the bowl's lowest point, where both curves run the same way
        new = S.transpose(S.splice(S.transpose(left), S.transpose(oo), cut, cut + more, 'first', 'first'))
        srcw = M.width(garamond(M, src))
        rsb = srcw - S.bounds(mirrored(src, 'cap' if cap else 'xh')(M)[0][0])[2]
        width = S.bounds(new)[2] + max(rsb, 20)
        return [new], [], width, M.anchors(base)
    return build


def stems_tallest(M, base):
    return M.tallest(base)


def stems_leftmost(M, base):
    return M.leftmost(base)


RECIPES = [
    ('bhook', 0x0253, hook_top('b')),
    ('dhook', 0x0257, hook_top('d')),
    ('hhook', 0x0266, hook_top('h')),
    ('khook', 0x0199, hook_top('k')),
    ('nhookleft', 0x0272, tail_bottom('n', stems_leftmost)),
    ('dtail', 0x0256, tail_bottom('d', stems_tallest, curl_right=True)),
    ('esh', 0x0283, esh),
    ('eopen', 0x025B, mirrored('ze-cy')),
    ('Eopen', 0x0190, mirrored('Ze-cy', 'cap')),
    ('oopen', 0x0254, mirrored('c')),
    ('Oopen', 0x0186, mirrored('C', 'cap')),
    ('Ereversed', 0x018E, mirrored('E', 'cap')),
    ('Dafrican', 0x0189, component('Eth')),
    ('eturned', 0x01DD, component('schwa')),
    ('ezh', 0x0292, component('dzeabkhasian-cy')),
    ('Ezh', 0x01B7, component('Dzeabkhasian-cy')),
    ('obarred', 0x0275, component('obarred-cy')),
    ('Obarred', 0x019F, component('Obarred-cy')),
    ('dcircumflexbelow', 0x1E13, with_mark_below('d')),
    ('Dcircumflexbelow', 0x1E12, with_mark_below('D')),
    ('lcircumflexbelow', 0x1E3D, with_mark_below('l')),
    ('Lcircumflexbelow', 0x1E3C, with_mark_below('L')),
    ('tcircumflexbelow', 0x1E71, with_mark_below('t')),
    ('Tcircumflexbelow', 0x1E70, with_mark_below('T')),
    ('verticallinebelowcomb', 0x0329, line_below),
    ('rstroke', 0x024D, with_bar('r', 'istroke')),
    ('Rstroke', 0x024C, with_bar('R', 'Istroke', at=0.3)),
    ('glottalstop', 0x0294, glottal),
    ('Nhookleft', 0x019D, n_left_hook),
    ('Fhook', 0x0191, tail_bottom('F', stems_tallest)),
    ('Khook', 0x0198, hook_top('K', lambda M, b: min(stems(M, M.paths(b), M.cap), key=lambda p: S.bounds(p)[0]), cap=True)),
    ('Bhook', 0x0181, cap_hook_left('B')),
    ('Dhook', 0x018A, cap_hook_left('D')),
    ('yhook', 0x01B4, arm_hook('y')),
    ('Yhook', 0x01B3, arm_hook('Y', cap=True)),
    ('gammalatin', 0x0263, gamma('v')),
    ('Gammaafrican', 0x0194, gamma('V', cap=True)),
    ('vhook', 0x028B, v_hook()),
    ('Vhook', 0x01B2, [v_hook(cap=True, frac=f) for f in (0.06, 0.03, 0.1, 0.14, 0.18, 0.22)]),
]


def apply(font):
    done = []
    for name, uni, build in RECIPES:
        tries = build if isinstance(build, list) else [build]
        for i, b in enumerate(tries):   # some cuts land on different curves in the two masters
            try:
                put(font, name, uni, b)
                break
            except AssertionError:
                if i == len(tries) - 1:
                    raise
        done.append(name)
    return done


if __name__ == '__main__':
    src, out = sys.argv[1], sys.argv[2]
    os.makedirs(out, exist_ok=True)
    for fn in ('Cormorant.glyphs', 'Cormorant-Italic.glyphs'):
        font = glyphsLib.GSFont(os.path.join(src, fn))
        print(fn, apply(font))
        font.save(os.path.join(out, fn))
