#!/usr/bin/env python3
"""
tools/fonts/build_gentium.py — the web subsets of Gentium Book Plus, the site's serif (ADR 0066).

Gentium Book Plus is SIL International's, under the SIL Open Font License 1.1
with no Reserved Font Name (SIL dropped them in version 6), so the subsets keep
the family's own name. The TTFs in assets/site/fonts/ are SIL's originals, as
Google Fonts serves them (6.101), and stay unmodified: dompdf embeds those.

    assets/site/fonts/GentiumBookPlus-<Style>.ttf  ->  GentiumBookPlus-<Style>.woff2

The subset keeps Latin with every extension, the combining marks, IPA (ɛ ɔ ɓ ɗ
ɣ ʋ), Latin Extended Additional (ẹ ọ ṣ ḓ ṱ …), punctuation and currency (₦),
and every OpenType feature, so stacked Yoruba tone marks still position.

    pip install fonttools brotli
    python3 tools/fonts/build_gentium.py
"""
from __future__ import annotations

import os

from fontTools.subset import Options, Subsetter
from fontTools.ttLib import TTFont

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
FONTS = os.path.join(ROOT, 'assets', 'site', 'fonts')
STYLES = ('Regular', 'Bold', 'Italic', 'BoldItalic')
RANGES = ('U+0000-02FF,U+0300-036F,U+1AB0-1AFF,U+1DC0-1DFF,U+1E00-1EFF,U+2000-206F,U+20A0-20CF,'
          'U+2100-214F,U+2190-21FF,U+2212,U+2215,U+25CC,U+A720-A7FF,U+FB00-FB06')


def unicodes(spec: str) -> list[int]:
    out: list[int] = []
    for part in spec.split(','):
        a, _, b = part.removeprefix('U+').partition('-')
        out.extend(range(int(a, 16), int(b or a, 16) + 1))
    return out


def main() -> None:
    for style in STYLES:
        src = os.path.join(FONTS, f'GentiumBookPlus-{style}.ttf')
        font = TTFont(src)
        opts = Options()
        opts.flavor = 'woff2'
        opts.layout_features = ['*']
        opts.name_IDs = ['*']
        opts.name_languages = ['*']
        opts.notdef_outline = True
        opts.glyph_names = False
        opts.hinting = False
        sub = Subsetter(options=opts)
        sub.populate(unicodes=unicodes(RANGES))
        sub.subset(font)
        out = os.path.join(FONTS, f'GentiumBookPlus-{style}.woff2')
        font.flavor = 'woff2'
        font.save(out)
        print(f'{out}: {os.path.getsize(out):,} bytes')


if __name__ == '__main__':
    main()
