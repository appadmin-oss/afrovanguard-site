"""Stroke-level editing of Glyphs source outlines.

Cormorant is drawn as overlapping strokes: n is a stem path plus an arch
path, Ŋ is N plus a tail path. New letters are made the way the designer made
his: by taking whole strokes from his letters and editing their points, never
by cutting finished outlines apart. Overlaps are removed when fontmake
compiles the font, as for every other letter in the family.

A path here is a list of nodes (x, y, kind, smooth) in the source's own order,
kind being 'line', 'curve' or 'offcurve' (Glyphs 3 cubic outlines). The
functions are pure: they take and return node lists, so the same edit runs on
every master and the masters stay compatible (asserted where it matters).
"""
from __future__ import annotations

import math

Node = tuple  # (x, y, kind, smooth)


# ── reading and writing glyphsLib paths ─────────────────────────────────────

def from_gs(path) -> list[Node]:
    return [(float(n.position.x), float(n.position.y), n.type, bool(n.smooth)) for n in path.nodes]


def to_gs(nodes: list[Node]):
    from glyphsLib.classes import GSPath, GSNode
    p = GSPath()
    p.closed = True
    for x, y, kind, smooth in nodes:
        p.nodes.append(GSNode((round(x, 2), round(y, 2)), kind, smooth))
    return p


# ── segments ─────────────────────────────────────────────────────────────────
# A closed path is a ring of segments. Each segment ends at an on-curve node;
# its kind is that node's kind and its off-curves are the ones before it.

def segments(nodes: list[Node]):
    """[(start, offs, end)], start/end being on-curve nodes, ring order."""
    n = len(nodes)
    first = next(i for i, nd in enumerate(nodes) if nd[2] != 'offcurve')
    ring = nodes[first + 1:] + nodes[:first + 1]   # ends with the first on-curve
    segs, offs, prev = [], [], nodes[first]
    for nd in ring:
        if nd[2] == 'offcurve':
            offs.append(nd)
            continue
        segs.append((prev, offs, nd))
        offs, prev = [], nd
    return segs


def join(segs) -> list[Node]:
    out = []
    for _, offs, end in segs:
        out += offs + [end]
    return out


def _lerp(a, b, t):
    return (a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t)


def _pts(seg):
    s, offs, e = seg
    return [(s[0], s[1])] + [(o[0], o[1]) for o in offs] + [(e[0], e[1])]


def _at(pts, t):
    """Point on a line (2 points) or cubic (4 points) at t."""
    while len(pts) > 1:
        pts = [_lerp(pts[i], pts[i + 1], t) for i in range(len(pts) - 1)]
    return pts[0]


def _split(pts, t):
    """de Casteljau: the two halves of a segment at t."""
    left, right, cur = [pts[0]], [pts[-1]], pts
    while len(cur) > 1:
        cur = [_lerp(cur[i], cur[i + 1], t) for i in range(len(cur) - 1)]
        left.append(cur[0]); right.insert(0, cur[-1])
    return left, right


def _roots(pts, y):
    """Parameters where the segment crosses height y (sign changes, bisected)."""
    out, n = [], 96
    prev = pts[0][1] - y
    for k in range(1, n + 1):
        t = k / n
        cur = _at(pts, t)[1] - y
        if prev == 0:
            prev = 1e-9
        if (prev < 0) != (cur < 0) and cur != 0:
            lo, hi = (k - 1) / n, t
            for _ in range(50):
                m = (lo + hi) / 2
                if ((_at(pts, m)[1] - y) < 0) == (prev < 0):
                    lo = m
                else:
                    hi = m
            out.append((lo + hi) / 2)
        prev = cur
    return out


def crossings(nodes: list[Node], y: float):
    """Each place the outline crosses height y: (segment index, is_line,
    'up'/'down', t)."""
    out = []
    for i, seg in enumerate(segments(nodes)):
        pts = _pts(seg)
        for t in _roots(pts, y):
            a, b = _at(pts, max(t - 1e-4, 0)), _at(pts, min(t + 1e-4, 1))
            out.append((i, not seg[1], 'up' if b[1] > a[1] else 'down', t))
    return out


def stem_at(nodes, y, which=None):
    """(left, right) of the one stem crossing height y."""
    cr = _pair(nodes, y, which)
    assert len(cr) == 2, f'not a plain stem at y={y}: {cr}'
    segs = segments(nodes)
    xs = sorted(_at(_pts(segs[i]), t)[0] for i, _, _, t in cr)
    return xs[0], xs[1]


def _pair(nodes, y, which):
    """The two crossings of one stroke at height y: all of them when there are
    two, else the leftmost or rightmost pair ('first' / 'last')."""
    segs = segments(nodes)
    cr = crossings(nodes, y)
    if which is None or len(cr) == 2:
        return cr
    cr = sorted(cr, key=lambda c: _at(_pts(segs[c[0]]), c[3])[0])
    return cr[:2] if which == 'first' else cr[-2:]


def part(nodes: list[Node], y: float, keep: str, which=None) -> tuple[list[Node], tuple, tuple]:
    """The run of the path on one side of y ('below' or 'above'), opened where
    the two edges of one stroke cross y (a curve is split there, its shape
    unchanged). Returns (nodes from entry to exit, entry point, exit point)."""
    segs = segments(nodes)
    cr = _pair(nodes, y, which)
    assert len(cr) == 2, f'cannot open at y={y}: {cr}'
    into = 'down' if keep == 'below' else 'up'
    ca = next(c for c in cr if c[2] == into)
    cb = next(c for c in cr if c[2] != into)
    assert ca[0] != cb[0], f'both edges in one segment at y={y}'
    n = len(segs)
    pa, pb = _pts(segs[ca[0]]), _pts(segs[cb[0]])
    _, ra = _split(pa, ca[3])
    lb, _ = _split(pb, cb[3])
    ea, eb = segs[ca[0]][2], segs[cb[0]][2]
    run = [(ra[0][0], y, 'line', False)]
    run += [(x, yy, 'offcurve', False) for x, yy in ra[1:-1]] + [ea]
    i = (ca[0] + 1) % n
    while i != cb[0]:
        run += list(segs[i][1]) + [segs[i][2]]
        i = (i + 1) % n
    run += [(x, yy, 'offcurve', False) for x, yy in lb[1:-1]]
    run.append((lb[-1][0], y, eb[2], False))
    return run, run[0][:2], run[-1][:2]


def splice(lower: list[Node], upper: list[Node], y: float, y_top: float = None,
           which_lower=None, which_upper=None) -> list[Node]:
    """One path: `lower` up to y and `upper` from y_top (default y) up, joined
    by the two stem edges (both paths must wind the same way). With y_top above
    y, the edges run straight from one stroke's width to the other's over that
    span: the taper a designer draws where two stems of different weight meet."""
    lo, _, _ = part(lower, y, 'below', which_lower)
    up, _, _ = part(upper, y if y_top is None else y_top, 'above', which_upper)
    # lo runs from its down-going edge round the bottom to its up-going edge;
    # up runs from its up-going edge round the top to its down-going edge, so
    # lo's last point joins up's first by a line, and up's last lo's first.
    return lo + up


def closed_part(nodes: list[Node], y: float, keep: str) -> list[Node]:
    """The run on one side of y, closed straight across at y: a stroke piece
    to lay over another stroke (the designer's overlapping construction)."""
    run, _, _ = part(nodes, y, keep)
    return run


# ── transforms ───────────────────────────────────────────────────────────────

def transform(nodes, a=1, b=0, c=0, d=1, e=0, f=0):
    return [(a * x + c * y + e, b * x + d * y + f, k, s) for x, y, k, s in nodes]


def shift(nodes, dx=0, dy=0):
    return transform(nodes, e=dx, f=dy)


def reverse(nodes: list[Node]) -> list[Node]:
    """The same outline wound the other way (needed after a mirror)."""
    segs = segments(nodes)
    out = []
    for s, offs, e in reversed(segs):
        kind = 'line' if not offs else 'curve'
        out += list(reversed(offs)) + [(s[0], s[1], kind, s[3])]
    return out


def mirror(nodes, axis_x: float, slant: float = 0.0, y0: float = 0.0):
    """Left to right about x = axis_x. In italic a plain mirror would lean the
    wrong way: the shear puts the lean back (x moves by 2·slant·(y − y0))."""
    m = transform(nodes, -1, 0, 0, 1, 2 * axis_x, 0)
    if slant:
        m = transform(m, 1, 0, 2 * slant, 1, -2 * slant * y0, 0)
    return reverse(m)


def bounds(nodes):
    xs = [n[0] for n in nodes]
    ys = [n[1] for n in nodes]
    return min(xs), min(ys), max(xs), max(ys)


def stem_box(left: float, right: float, y0: float, y1: float, slant: float = 0.0, winding_like=None):
    """A plain stem (four corners), leaning with the italic. Its winding
    matches `winding_like` (a path) so it can be spliced with it."""
    s = slant
    nodes = [(left + s * y0, y0, 'line', False), (right + s * y0, y0, 'line', False),
             (right + s * y1, y1, 'line', False), (left + s * y1, y1, 'line', False)]
    if winding_like is not None and (area(nodes) > 0) != (area(winding_like) > 0):
        nodes = reverse(nodes)
    return nodes


def area(nodes) -> float:
    pts = [(n[0], n[1]) for n in nodes if n[2] != 'offcurve']
    return sum(pts[i - 1][0] * pts[i][1] - pts[i][0] * pts[i - 1][1] for i in range(len(pts))) / 2


def compatible(a: list[Node], b: list[Node]) -> bool:
    return len(a) == len(b) and all(x[2] == y[2] for x, y in zip(a, b))


def plain(nodes, y) -> bool:
    return len(crossings(nodes, y)) == 2


def straight_bands(nodes, step: float = 2.0):
    """The height ranges where the path is one stem with two straight edges."""
    _, y0, _, y1 = bounds(nodes)
    bands, start, y = [], None, y0 + step
    while y < y1:
        if plain(nodes, y):
            start = y if start is None else start
        elif start is not None:
            bands.append((start, y - step)); start = None
        y += step
    if start is not None:
        bands.append((start, y - step))
    return bands


def pick(nodes, want: float, lo: float = -1e9, hi: float = 1e9) -> float:
    """The straight height nearest `want`, kept within [lo, hi]."""
    best = None
    for a, b in straight_bands(nodes):
        a, b = max(a + 3, lo), min(b - 3, hi)
        if a > b:
            continue
        y = min(max(want, a), b)
        if best is None or abs(y - want) < abs(best - want):
            best = y
    assert best is not None, f'no straight stem near {want}'
    return best


def upright_centre(nodes, y, slant):
    l, r = stem_at(nodes, y)
    return (l + r) / 2 - slant * y


def rotate(nodes, angle: float, cx: float = 0.0, cy: float = 0.0):
    """Turned by `angle` radians (anticlockwise) about (cx, cy): the shape
    and its weights unchanged, as a designer turns a stroke."""
    c, s_ = math.cos(angle), math.sin(angle)
    return transform(nodes, c, s_, -s_, c, cx - c * cx + s_ * cy, cy - s_ * cx - c * cy)


def transpose(nodes):
    """x and y swapped (and the winding put back), so a cut at a height can
    be made at an x instead."""
    return reverse([(y, x, k, s) for x, y, k, s in nodes])


def redundant(nodes) -> set[int]:
    """Indices of points that do nothing: a line node on a straight run between
    two lines, or the end of a line of no length (Font Bakery's colinear and
    zero-length checks). Removing them leaves the outline unchanged."""
    out, n = set(), len(nodes)
    for i, (x, y, k, _) in enumerate(nodes):
        if k != 'line':
            continue
        prv, nxt = nodes[i - 1], nodes[(i + 1) % n]
        if prv[2] != 'offcurve' and abs(x - prv[0]) < 0.01 and abs(y - prv[1]) < 0.01:
            out.add(i)
            continue
        if prv[2] == 'offcurve' or nxt[2] != 'line':
            continue
        cross = (x - prv[0]) * (nxt[1] - y) - (y - prv[1]) * (nxt[0] - x)
        seg = math.hypot(x - prv[0], y - prv[1]) * math.hypot(nxt[0] - x, nxt[1] - y)
        if seg and abs(cross) / seg < 0.02:   # a bend of about a degree or less
            out.add(i)
    # never two neighbours at once: each test assumed the other stays
    keep, last = set(), None
    for i in sorted(out):
        if last is None or i != last + 1:
            keep.add(i)
            last = i
    return keep
