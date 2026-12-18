#!/usr/bin/env python3
"""
tools/fonts/build_cormorant.py — the site's Cormorant Garamond, compiled from
the designer's own sources with the letters African languages need.

Cormorant Garamond has no ɓ ɗ ƙ ƴ ɛ ɔ ǝ ɖ ɣ ʋ and the rest that Hausa,
Fulfulde, Ewe, Twi, Kanuri, Venda and Yoruba need. The letters are not drawn
over finished fonts. They are added to Christian Thalmann's Glyphs sources
(github.com/CatharsisFonts/Cormorant) the way his own letters are made.
cormorant_africa.py takes his strokes (b's stem, f's arch and ball, j's tail,
Ŋ's tail, the ɨ bar, his marks), edits their points, and gives every letter a
layer in both masters (Light and Bold), so each weight is interpolated by
fontmake like every other letter.

Steps:
  1. fetch sources/Cormorant.glyphs and Cormorant-Italic.glyphs (pinned by
     SHA-256; a changed upstream stops the build until it is checked);
  2. add the letters (cormorant_africa.apply);
  3. fontmake the Cormorant Garamond instances the site uses (Regular,
     Medium, SemiBold, Bold, Medium Italic);
  4. write, per weight:
       assets/site/fonts/CormorantGaramond-<w>.ttf    Google's coverage + Africa
                                                     (dompdf and GD read these)
       assets/site/fonts/CormorantGaramond-<w>.woff2  the Latin subset browsers load
       assets/site/fonts/africa/AfricaSerif-<w>.woff2 only the letters fonts.css sends
                                                     there by unicode-range.

The coverage of the first two is in cormorant-coverage.json; the Africa
range is read from fonts.css itself, so the CSS and the file cannot disagree.

Needs Python 3 with fontmake, glyphsLib, fontTools and brotli:
    pip install fontmake brotli
    python3 tools/fonts/build_cormorant.py [--sources DIR]
Licence: OFL 1.1 (fonts/licenses/). Cormorant has no Reserved Font Name.
"""
from __future__ import annotations

import argparse
import glob
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import urllib.request

from fontTools.subset import Options, Subsetter
from fontTools.ttLib import TTFont

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..'))
FONTS = os.path.join(ROOT, 'assets', 'site', 'fonts')
sys.path.insert(0, HERE)
import cormorant_africa  # noqa: E402

UPSTREAM = 'https://raw.githubusercontent.com/CatharsisFonts/Cormorant/master/sources/'
SOURCES = {
    'Cormorant.glyphs': 'b4d275263176fb837b59bd0c2faf57aa35aa28c1d256bed7f1ad3de62202818a',
    'Cormorant-Italic.glyphs': '8d590e6651452730e3061a0864992ce157c7eb0fba911a9b29c64673e5da739b',
}
# site weight -> (source, fontmake instance, fontmake output style)
WEIGHTS = {
    '400': ('Cormorant.glyphs', 'Cormorant Garamond Regular', 'Regular'),
    '500': ('Cormorant.glyphs', 'Cormorant Garamond Medium', 'Medium'),
    '600': ('Cormorant.glyphs', 'Cormorant Garamond SemiBold', 'SemiBold'),
    '700': ('Cormorant.glyphs', 'Cormorant Garamond Bold', 'Bold'),
    '500-italic': ('Cormorant-Italic.glyphs', 'Cormorant Garamond Medium Italic', 'MediumItalic'),
}
AFRICA_FAMILY = 'Cormorant Garamond Africa'
# The layout features Google's static Cormorant Garamond v4.001 files carry.
# The sources have many more (small caps, stylistic sets); the site uses none,
# and their glyphs would nearly double every file.
FEATURES = ['calt', 'ccmp', 'dnom', 'frac', 'liga', 'lnum', 'locl', 'numr', 'tnum', 'kern', 'mark', 'mkmk']
FEATURES_ITALIC = FEATURES + ['pnum']
NOTE = ('Letters for African languages (ɓ ɗ ƙ ƴ ɛ ɔ ǝ ɖ ɣ ʋ ɲ ʃ ʒ ʔ Ɓ Ɗ Ƙ Ƴ Ɛ Ɔ Ǝ Ɖ Ɣ Ʋ Ɲ Ʒ ḓ ḽ ṱ, '
        'U+0329) added to the Glyphs sources by Afrovanguard from the designer\'s own strokes '
        '(tools/fonts/cormorant_africa.py).')


def parse_ranges(text: str) -> list[int]:
    out = []
    for part in re.split(r'\s*,\s*', text.strip()):
        part = part.replace('U+', '')
        if not part:
            continue
        a, _, b = part.partition('-')
        out += range(int(a, 16), int(b or a, 16) + 1)
    return out


def africa_range() -> list[int]:
    css = open(os.path.join(FONTS, '..', 'fonts.css'), encoding='utf-8').read()
    for block in re.findall(r'@font-face\s*\{[^}]*\}', css):
        if 'AfricaSerif-400.woff2' in block:
            return parse_ranges(re.search(r'unicode-range:\s*([^;}]+)', block).group(1))
    raise SystemExit('fonts.css has no AfricaSerif face')


def fetch(dest: str) -> None:
    os.makedirs(dest, exist_ok=True)
    for name, sha in SOURCES.items():
        path = os.path.join(dest, name)
        if not os.path.exists(path):
            print('fetching', name)
            urllib.request.urlretrieve(UPSTREAM + name, path)
        got = hashlib.sha256(open(path, 'rb').read()).hexdigest()
        if got != sha:
            raise SystemExit(f'{name}: upstream changed (sha256 {got}). Proof the letters against it, then update SOURCES.')


def compile_fonts(src: str, work: str) -> dict[str, str]:
    import glyphsLib
    edited = os.path.join(work, 'edited')
    os.makedirs(edited, exist_ok=True)
    for name in SOURCES:
        font = glyphsLib.GSFont(os.path.join(src, name))
        print(name, '+', len(cormorant_africa.apply(font)), 'letters')
        font.save(os.path.join(edited, name))
    out = os.path.join(work, 'ttf')
    built = {}
    for w, (source, instance, style) in WEIGHTS.items():
        subprocess.run(['fontmake', '-g', os.path.join(edited, source), '-i', f'^{instance}$',
                        '-o', 'ttf', '--output-dir', out, '--no-autohint'], check=True,
                       stdout=subprocess.DEVNULL)
        built[w] = os.path.join(out, f'CormorantGaramond-{style}.ttf')
        assert os.path.exists(built[w]), built[w]
    return built


def straighten(font: TTFont, unicodes: list[int]) -> int:
    """Overlap removal leaves a point wherever one of our strokes crossed a
    straight edge of the designer's. On a straight run it does nothing; drop it
    (only in the letters added here, never in the designer's own)."""
    glyf, cmap, dropped = font['glyf'], font.getBestCmap(), 0
    for u in unicodes:
        name = cmap.get(u)
        g = glyf[name] if name else None
        if g is None or g.isComposite() or g.numberOfContours <= 0:
            continue
        coords, ends, flags = list(g.coordinates), list(g.endPtsOfContours), list(g.flags)
        keep, start = [], 0
        for end in ends:
            idx = list(range(start, end + 1))
            n = len(idx)
            for j, i in enumerate(idx):
                pi, ni = idx[j - 1], idx[(j + 1) % n]
                if n > 3 and flags[i] & 1 and flags[pi] & 1 and flags[ni] & 1:
                    (x0, y0), (x1, y1), (x2, y2) = coords[pi], coords[i], coords[ni]
                    ln = ((x2 - x0) ** 2 + (y2 - y0) ** 2) ** 0.5
                    if ln and abs((x1 - x0) * (y2 - y0) - (y1 - y0) * (x2 - x0)) / ln < 0.75 \
                            and min(x0, x2) - 1 <= x1 <= max(x0, x2) + 1 and min(y0, y2) - 1 <= y1 <= max(y0, y2) + 1:
                        dropped += 1
                        continue
                keep.append(i)
            start = end + 1
        if len(keep) == len(coords):
            continue
        from fontTools.ttLib.tables._g_l_y_f import GlyphCoordinates
        new_ends, k = [], 0
        for end in ends:
            k += sum(1 for i in keep if i <= end) - (new_ends[-1] + 1 if new_ends else 0)
            new_ends.append(k - 1)
        g.coordinates = GlyphCoordinates([coords[i] for i in keep])
        g.flags = bytearray(flags[i] for i in keep)
        g.endPtsOfContours = new_ends
        g.recalcBounds(glyf)
    return dropped


def subset(path: str, unicodes: list[int], flavor: str | None, features: list[str]) -> TTFont:
    font = TTFont(path)
    opts = Options()
    opts.layout_features = features
    opts.name_IDs = ['*']
    opts.name_languages = ['*']
    opts.notdef_outline = True
    opts.glyph_names = False
    opts.hinting = False
    opts.flavor = flavor
    cmap = font.getBestCmap()
    sub = Subsetter(opts)
    sub.populate(unicodes=[u for u in unicodes if u in cmap])
    sub.subset(font)
    font.flavor = flavor
    return font


def note(font: TTFont, family: str | None = None, weight: str = '') -> None:
    name = font['name']
    if family:
        style = 'Italic' if 'italic' in weight else 'Regular'
        w = weight.split('-')[0]
        ps = 'CormorantGaramondAfrica-' + w + ('Italic' if style == 'Italic' else '')
        for rec in list(name.names):
            if rec.nameID in (1, 16):
                rec.string = family
            elif rec.nameID in (2, 17):
                rec.string = style
            elif rec.nameID == 3:
                rec.string = ps + ';afrovanguard'
            elif rec.nameID == 4:
                rec.string = f'{family} {w}' + (' Italic' if style == 'Italic' else '')
            elif rec.nameID == 6:
                rec.string = ps
    for rec in list(name.names):
        if rec.nameID == 5 and 'Afrovanguard' not in rec.toUnicode():
            rec.string = rec.toUnicode() + '; African letters added by Afrovanguard'
    name.setName(NOTE, 10, 3, 1, 0x409)


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument('--sources', default=os.path.join(os.path.expanduser('~'), '.cache', 'cormorant-sources'))
    ap.add_argument('--keep', help='keep the work directory here (the edited .glyphs and full TTFs)')
    args = ap.parse_args()
    fetch(args.sources)
    cover = json.load(open(os.path.join(HERE, 'cormorant-coverage.json')))
    africa = africa_range()
    work = args.keep or tempfile.mkdtemp(prefix='cormorant-')
    built = {w: os.path.join(work, 'ttf', f'CormorantGaramond-{st}.ttf') for w, (_, _, st) in WEIGHTS.items()}
    if not (args.keep and all(os.path.exists(p) for p in built.values()) and os.environ.get('REUSE')):
        built = compile_fonts(args.sources, work)
    os.makedirs(os.path.join(FONTS, 'africa'), exist_ok=True)
    for w, path in built.items():
        full = TTFont(path)
        print(w, 'straightened', straighten(full, africa), 'points')
        full.save(path)
        c = cover['italic' if 'italic' in w else 'roman']
        feats = FEATURES_ITALIC if 'italic' in w else FEATURES
        ttf = subset(path, parse_ranges(c['ttf']) + africa, None, feats)
        note(ttf)
        ttf.save(os.path.join(FONTS, f'CormorantGaramond-{w}.ttf'))
        web = subset(path, parse_ranges(c['woff2']), 'woff2', feats)
        note(web)
        web.save(os.path.join(FONTS, f'CormorantGaramond-{w}.woff2'))
        afr = subset(path, africa, 'woff2', feats)
        missing = [f'{u:04X}' for u in africa if u not in afr.getBestCmap()]
        if missing:
            raise SystemExit(f'{w}: fonts.css sends {" ".join(missing)} to AfricaSerif but the font has none')
        note(afr, AFRICA_FAMILY, w)
        afr.save(os.path.join(FONTS, 'africa', f'AfricaSerif-{w}.woff2'))
        print(w, 'ttf', len(ttf.getBestCmap()), 'woff2', len(web.getBestCmap()), 'africa', len(afr.getBestCmap()))
    if not args.keep:
        shutil.rmtree(work, ignore_errors=True)
    # The letters Cormorant's own strokes drew badly are replaced with Gentium's, fitted
    # and thinned to each weight (ADR 0070). Always last, so a rebuild keeps them.
    import africa_from_gentium
    africa_from_gentium.main()


if __name__ == '__main__':
    main()
