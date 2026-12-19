#!/usr/bin/env python3
"""
tools/fonts/build_sans_subsets.py — the site's Source Sans 3 web subsets, under a name of their own.

Source Sans 3 is licensed under the SIL Open Font License with the Reserved
Font Name "Source". A subset is a Modified Version under the OFL, and a
Modified Version may not carry a Reserved Font Name. So the WOFF2 files
browsers get are built from the original TTFs (which stay as they are, for
dompdf and the card renderer) and renamed "Afrovanguard Sans":

    assets/site/fonts/SourceSans3-<w>.ttf  ->  assets/site/fonts/AfrovanguardSans-<w>.woff2

The copyright line is kept; the description says what was changed and from
what. Cormorant Garamond reserves no name, so its subsets keep theirs.

    pip install fonttools brotli
    python3 tools/fonts/build_sans_subsets.py
"""
from __future__ import annotations

import os

from fontTools.subset import Options, Subsetter
from fontTools.ttLib import TTFont

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
FONTS = os.path.join(ROOT, 'assets', 'site', 'fonts')
WEIGHTS = {'300': 'Light', '400': 'Regular', '500': 'Medium', '600': 'SemiBold', '700': 'Bold', '800': 'ExtraBold'}
FAMILY = 'Afrovanguard Sans'
# The web subset's ranges (docs/performance.md): Latin with its extensions and
# combining marks (Yorùbá's ẹ ọ ṣ and tones), punctuation, the naira sign.
RANGES = ('U+0000-024F,U+0300-036F,U+1E00-1EFF,U+2000-206F,U+20A0-20CF,U+2100-214F,'
          'U+2190-21FF,U+2212,U+2215,U+25A0-25FF,U+2713,U+2715,U+FB00-FB06')


def unicodes(spec: str) -> list[int]:
    out = []
    for part in spec.split(','):
        a, _, b = part.removeprefix('U+').partition('-')
        out.extend(range(int(a, 16), int(b or a, 16) + 1))
    return out


def rename(font: TTFont, weight: str) -> None:
    style = WEIGHTS[weight]
    ps = f'AfrovanguardSans-{style}'
    note = ('Modified (subset for the web) from Source Sans 3 by Afrovanguard; '
            'renamed, as the SIL Open Font License requires, since "Source" is a Reserved Font Name.')
    name = font['name']
    # Typographic family/subfamily (16/17) are dropped and rewritten below with the rest.
    name.names = [r for r in name.names if r.nameID not in (16, 17, 21, 22)]
    for rec in name.names:
        if rec.nameID == 1:
            rec.string = FAMILY if weight in ('400', '700') else f'{FAMILY} {style}'
        elif rec.nameID == 2:
            rec.string = 'Bold' if weight == '700' else 'Regular'
        elif rec.nameID == 3:
            rec.string = f'{ps};afrovanguard'
        elif rec.nameID == 4:
            rec.string = f'{FAMILY} {style}'
        elif rec.nameID == 6:
            rec.string = ps
    name.setName(FAMILY, 16, 3, 1, 0x409)
    name.setName(style, 17, 3, 1, 0x409)
    name.setName(note, 10, 3, 1, 0x409)
    for nid in (16, 17):
        name.setName(FAMILY if nid == 16 else style, nid, 1, 0, 0)
    # The Mac-platform family records, where present, follow the Windows ones.
    for rec in name.names:
        if rec.platformID == 1 and rec.nameID in (1, 3, 4, 6):
            win = name.getName(rec.nameID, 3, 1, 0x409)
            if win is not None:
                rec.string = win.toUnicode()


def build(weight: str) -> str:
    font = TTFont(os.path.join(FONTS, f'SourceSans3-{weight}.ttf'))
    opts = Options()
    opts.layout_features = ['*']
    opts.hinting = False
    opts.name_IDs = ['*']
    opts.name_languages = ['*']
    opts.notdef_outline = True
    sub = Subsetter(opts)
    sub.populate(unicodes=unicodes(RANGES))
    sub.subset(font)
    rename(font, weight)
    font.flavor = 'woff2'
    dst = os.path.join(FONTS, f'AfrovanguardSans-{weight}.woff2')
    font.save(dst)
    return dst


if __name__ == '__main__':
    for w in WEIGHTS:
        print(build(w))
