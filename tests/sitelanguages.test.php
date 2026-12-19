<?php
/**
 * tests/sitelanguages.test.php — P51: read the site in African languages.
 *
 * A globe button in the header and the phone menu opens a searchable list of 51
 * languages (Nigeria's first). Picking one translates the page in place through
 * Google's free website translator, loaded only then; the choice carries to the
 * next page and English puts the original back. Names (the brand) are never
 * translated. See ADR 0056.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$r      = AV_ROOT;
$js     = (string) file_get_contents("$r/assets/site/lang.js");
$css    = (string) file_get_contents("$r/assets/site/lang.css");
$chrome = (string) file_get_contents("$r/partials/avh-chrome.php");
$avhJs  = (string) file_get_contents("$r/assets/site/avh.js");
$chJs   = (string) file_get_contents("$r/assets/site/chioma.js");
$a11y   = (string) file_get_contents("$r/lib/A11y.php");
$sec    = (string) file_get_contents("$r/lib/security.php");
$ht     = (string) file_get_contents("$r/.htaccess");
$priv   = (string) file_get_contents("$r/privacy-policy/index.php");

/* ── the one list ── */
$from = (int) strpos($js, 'var LANGS = [');
$block = substr($js, $from, (int) strpos($js, "\n  ];", $from) - $from);
preg_match_all("/\\['([a-zA-Z-]+)', '/", $block, $m);
$codes = $m[1];
$want = ['ha','yo','ig','ff','kr','tiv','aa','af','am','ar','bm','bci','ny','din','dyu','ee','fon','gaa','kg','rw','ktu','kri','ln','lg','luo',
         'mg','ndc-ZW','nr','nus','om','sg','nso','st','sn','so','sw','ss','ber-Latn','ber','ti','lua','ts','tn','tum','ak','ve','wo','xh','zu','fr','pt'];
ck('languages: the list holds exactly the 51 languages checked against Google\'s engine', count($codes) === 51 && $codes === $want);
ck('languages: no code is listed twice', count(array_unique($codes)) === count($codes));
ck('languages: Nigeria\'s six come first, in their own group',
   str_contains($js, "['ha', 'Hausa', 'Hausa', 'Nigeria, Niger, Ghana', 1], ['yo', 'Yorùbá', 'Yoruba', 'Nigeria, Benin', 1], ['ig', 'Asụsụ Igbo', 'Igbo', 'Nigeria', 1],")
   && str_contains($js, "['tiv', 'Tiv', 'Tiv', 'Nigeria', 1],")
   && str_contains($js, "group('Spoken in Nigeria', LANGS.filter(function (l) { return l[4] === 1; }), cur),"));
ck('languages: each shows in its own name (spoken form), with the English name beside it',
   str_contains($js, "el('span', { 'class': 'av-lang-own notranslate', lang: l[0].split('-')[0]"));
ck('languages: Arabic reads right to left', str_contains($js, "['ar', 'العربية', 'Arabic', 'North Africa, Sudan', 0, 'rtl']")
   && str_contains($js, "root.setAttribute('dir', l && l[5] === 'rtl' ? 'rtl' : (root.getAttribute('data-dir-orig') || 'ltr'));"));
ck('languages: the engine is told only the listed languages', str_contains($js, "includedLanguages: LANGS.map(function (l) { return l[0]; }).join(',')"));

/* ── Google only on choice ── */
ck('languages: the engine is Google\'s website translator', str_contains($js, "ENGINE = 'https://translate.google.com/translate_a/element.js?cb=avLangReady'"));
ck('languages: the engine script is added in one place only', substr_count($js, 's.src = ENGINE') === 1 && substr_count($js, 'ENGINE') === 2);
ck('languages: the engine is loaded only by a choice, or a choice made on an earlier page',
   substr_count($js, 'loadEngine()') === 3 && substr_count($js, 'function loadEngine()') === 1
   && str_contains($js, "loadEngine().then(function () { drive(code);")
   && str_contains($js, "if (cur !== ORIGIN) loadEngine().catch("));
ck('languages: a translator that cannot be reached says so and falls back to English',
   str_contains($js, "remember(ORIGIN); shape(ORIGIN);\n      say('The translator could not be reached. Check the connection and try again.');"));

/* ── the choice ── */
ck('languages: the choice is Google\'s own cookie, for a year, same-site',
   str_contains($js, "'googtrans=/' + ORIGIN + '/' + code + '; path=/; max-age=31536000; samesite=lax' + d"));
ck('languages: on the live site the cookie covers every subdomain', str_contains($js, "if (/(^|\\.)afrovanguard\\.org\\.ng$/.test(h)) out.push('; domain=.afrovanguard.org.ng');"));
ck('languages: English removes the cookie and reloads a clean page',
   str_contains($js, "code === ORIGIN ? 'googtrans=; path=/; max-age=0' + d")
   && str_contains($js, "if (code === ORIGIN) { location.reload(); return; }"));
ck('languages: an unknown code in the cookie is read as English', str_contains($js, "return m && BY[m[1]] ? m[1] : ORIGIN;"));

/* ── the suggestion ── */
ck('languages: the browser\'s language is suggested once, never to an English reader',
   str_contains($js, "if (base === 'en') return true;") && str_contains($js, "localStorage.setItem('av.lang.asked', '1')"));
ck('languages: the suggestion waits while the cookie notice or Chioma\'s greeting is up',
   str_contains($js, "if (doc.querySelector('.av-cc:not([hidden]), .chioma-greet.show')) {"));
ck('languages: Chioma\'s nudge waits while the suggestion is up',
   str_contains($chJs, "function asking() { return !!document.querySelector('.av-lang-ask'); }")
   && str_contains($chJs, "if (tucked() || asking()) { schedule(8000); return; }")
   && str_contains($chJs, "if (tucked() || asking()) { bubbleTimer = setTimeout(first, 4000); return; }"));

/* ── the button, everywhere ── */
$t = SiteLanguages::trigger();
ck('languages: the button is not translated, opens a dialog and is named', str_contains($t, 'class="av-lb notranslate" data-lang-open aria-haspopup="dialog"')
   && str_contains($t, 'aria-haspopup="dialog" aria-label="Language: English. Change language"')
   && !str_contains($t, 'aria-controls') && !str_contains($t, 'aria-expanded')   // the panel is built on first open: the script states both
   && str_contains($js, "if (!b.hasAttribute('aria-expanded')) b.setAttribute('aria-expanded', 'false');")
   && str_contains($js, "b.setAttribute('aria-expanded', 'true'); b.setAttribute('aria-controls', 'av-lang'); });"));
ck('languages: the header, the narrow header and the phone menu each carry it', substr_count($chrome, '<?= SiteSearch::trigger(\'icon\') ?><?= SiteLanguages::trigger() ?>') === 3);
ck('languages: the brand is never translated', substr_count($chrome, '<span class="notranslate">Afrovanguard</span>') >= 2);
ck('languages: opening it from the phone menu closes the menu', str_contains($avhJs, "\$('[data-lang-open]', drawer)?.addEventListener('click', () => close(false), true);"));
ck('languages: every dynamic page\'s head loads it', str_contains($a11y, 'SiteLanguages::head()'));
ck('languages: the head tags are the stamped stylesheet and a deferred script',
   str_contains(SiteLanguages::head(), '/assets/site/lang.css') && str_contains(SiteLanguages::head(), '/assets/site/lang.js') && str_contains(SiteLanguages::head(), ' defer></script>'));
$static = ['index.html', 'about.html', 'contact.html', 'donate.html', 'expressions/index.html', '403.html', '404.html', '429.html', '500.html', '503.html', 'member.html'];
$missing = array_values(array_filter($static, function ($f) use ($r) {
    $h = (string) @file_get_contents("$r/$f");
    return !preg_match('#/assets/site/lang\.css(\?v=[^"]+)?"#', $h) || !preg_match('#/assets/site/lang\.js(\?v=[^"]+)?" defer#', $h);
}));
ck('languages: every static page loads it' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''), $missing === []);

/* ── the look ── */
ck('languages: Google\'s own bar and tooltips never show', str_contains($css, 'html.av-translated body{top:0!important;position:static!important}') && str_contains($css, '#goog-gt-tt'));
ck('languages: below 480px the narrow header leaves the globe to the phone menu', str_contains($css, '@media (max-width:479px){.avh-narrow .av-lb{display:none}}'));
$base = strpos($css, '.av-lang-ask{position:fixed;');
$lift = strpos($css, '@media (max-width:599px){.av-lang-ask{bottom:calc(88px + env(safe-area-inset-bottom))}}');
ck('languages: on a phone the suggestion sits above the launchers (after the base rule, so it wins)', $base !== false && $lift !== false && $lift > $base);

/* ── the security policy lets the translator in, in both copies ── */
foreach (['lib/security.php' => $sec, '.htaccess' => $ht] as $name => $src) {
    preg_match($name === '.htaccess' ? '/script-src[^;"]*/' : '/\$script = "[^"]*"/', $src, $sm); preg_match('/connect-src[^;"]*/', $src, $cm); preg_match('/style-src[^;"]*/', $src, $stm);
    ck("languages: $name lets the translator's scripts run", str_contains($sm[0] ?? '', 'https://translate.google.com') && str_contains($sm[0] ?? '', 'https://translate.googleapis.com'));
    ck("languages: $name lets it fetch translations", str_contains($cm[0] ?? '', 'https://translate-pa.googleapis.com') && str_contains($cm[0] ?? '', 'https://translate.googleapis.com'));
    ck("languages: $name lets its stylesheet load", str_contains($stm[0] ?? '', 'https://www.gstatic.com'));
}

/* ── privacy ── */
ck('languages: the privacy policy names the cookie and says Google is reached only after a choice',
   str_contains($priv, '<code>googtrans</code>') && str_contains($priv, 'only after you pick a language from the globe button. Until then nothing is sent to Google.'));

/* ── P51b: names stay as written ── */
foreach (['CACENTRE', 'NextGen Vanguard', 'Afrovanguard Diary', 'Afrovanguard Academy', 'VanQuest', 'Circle of Influence', 'Africa GATES', 'Chioma', 'Kingdom Advancement Project', 'Street-To-Stardom'] as $term)
    ck("names: \"$term\" is never translated", str_contains($js, "'$term'"));
ck('names: kept before the engine runs, both on a choice and on a page opened in a language',
   str_contains($js, "shape(code); close();\n    protect(); watch();\n")
   && str_contains($js, "if (cur !== ORIGIN) { protect(); watch(); }\n    if (cur !== ORIGIN) loadEngine()"));
ck('names: nothing is touched on an English page (protect runs only once translating)', substr_count($js, 'protect();') === 2);
ck('names: a kept word is marked both ways Google honours', str_contains($js, "el('span', { 'class': 'notranslate av-keep', translate: 'no', text: s.slice(start, end) })"));
ck('names: the spaces either side go inside the kept word, so translated words do not run into it',
   str_contains($js, "while (start > at && /\\s/.test(s.charAt(start - 1))) start--;") && str_contains($js, "while (end < s.length && /\\s/.test(s.charAt(end))) end++;"));
ck('names: whole words only, longest term first', str_contains($js, ".sort(function (a, b) { return b.length - a.length; })")
   && str_contains($js, "'(^|[^\\\\p{L}\\\\p{N}])((?:' + terms.join('|') + ')s?)(?=$|[^\\\\p{L}\\\\p{N}])', 'gu'"));
ck('names: projects and people named in the page\'s structured data (in its head) are kept',
   str_contains($js, "doc.querySelectorAll('script[type=\"application/ld+json\"]')") && str_contains($js, '/^(Project|Person|Organization|NGO|EducationalOrganization|Course)$/'));
ck('names: a link is a name only when its words are its own address (so "Read the record" is still translated)',
   str_contains($js, "if (st && (st === m[1] || (st.length >= 60 && m[1] === st.slice(0, 60).replace(/-+$/, '')))) { a.classList.add('notranslate'); addName(t); }"));
ck('names: forms, code and Google\'s own wrappers are never rewritten', str_contains($js, 'var SKIP = /^(SCRIPT|STYLE|NOSCRIPT|TEXTAREA|INPUT|SELECT|OPTION|CODE|PRE|FONT|svg)$/;')
   && str_contains($js, 'e.isContentEditable'));
ck('names: content added later (search results, Chioma) is kept too', str_contains($js, "watcher.observe(doc.body, { childList: true, subtree: true });"));
ck('names: every person\'s name is marked where it is drawn', str_contains(av_name_html('Ada Okafor'), 'class="nm notranslate"'));

/* ── P51b: letters and scripts ── */
$fc = (string) file_get_contents("$r/assets/site/fonts.css");
preg_match_all("/@font-face\\{font-family:'([^']+)';font-style:(\\w+);font-weight:([\\d ]+);font-display:swap;src:url\\('\\/assets\\/site\\/fonts\\/africa\\/([A-Za-z0-9-]+\\.woff2)'\\) format\\('woff2'\\);unicode-range:([^}]+)\\}/", $fc, $ff, PREG_SET_ORDER);
ck('fonts: 47 faces for African letters and scripts', count($ff) === 47);
ck('fonts: each is under a family the site already uses, so every rule gets it', $ff !== [] && array_reduce($ff, fn($ok, $f) => $ok && in_array($f[1], ['Source Sans 3', 'Cormorant Garamond'], true), true));
ck('fonts: each is at one exact weight (a range never joins an exact weight in Chrome)', $ff !== [] && array_reduce($ff, fn($ok, $f) => $ok && preg_match('/^\d{3}$/', $f[3]) === 1, true));
ck('fonts: each is limited by unicode-range, so an English page downloads none', $ff !== [] && array_reduce($ff, fn($ok, $f) => $ok && !str_contains($f[5], 'U+0000') && !str_contains($f[5], 'U+0-'), true));
$missing = array_values(array_unique(array_filter(array_map(fn($f) => $f[4], $ff), fn($f) => !is_file("$r/assets/site/fonts/africa/$f"))));
ck('fonts: every file is there' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''), $missing === []);
$covers = function (string $range, int $cp): bool {
    foreach (explode(',', $range) as $p) { $p = trim($p); if (!preg_match('/^U\+([0-9A-F]+)(?:-([0-9A-F]+))?$/i', $p, $m)) continue; $lo = hexdec($m[1]); $hi = isset($m[2]) ? hexdec($m[2]) : $lo; if ($cp >= $lo && $cp <= $hi) return true; }
    return false;
};
foreach (['Source Sans 3' => [400, 700], 'Cormorant Garamond' => [400, 600]] as $fam => $weights) foreach ($weights as $w)
    foreach (['ɗ (Hausa)' => 0x0257, 'ƙ (Hausa)' => 0x0199, 'ɛ (Ewe, Twi)' => 0x025B, 'ɔ' => 0x0254, 'ḓ (Venda)' => 0x1E13, 'ǝ (Kanuri)' => 0x01DD, 'አ (Ge\'ez)' => 0x12A0, 'ⵜ (Tifinagh)' => 0x2D5C, 'ع (Arabic)' => 0x0639] as $lbl => $cp)
        ck("fonts: $fam $w has $lbl", (bool) array_filter($ff, fn($f) => $f[1] === $fam && $f[2] === 'normal' && (int) $f[3] === $w && $covers($f[5], $cp)));
ck('fonts: Source Sans\'s own African letters are tried before Noto Sans (the later rule wins)',
   strpos($fc, "africa/NotoSans-africa.woff2") < strpos($fc, "africa/AfricaSans-400.woff2"));
ck('fonts: subsets of fonts with reserved names carry their own name, and the licence is there',
   !preg_match('/africa\/(SourceSans|Gentium)/', $fc) && is_file("$r/assets/site/fonts/licenses/africa-fonts-OFL.txt")
   && str_contains((string) file_get_contents("$r/assets/site/fonts/licenses/africa-fonts-OFL.txt"), 'do not use the Reserved Font Name'));

/* Headings: Cormorant with its African letters, one file per weight the site
   uses (ADR 0058). Some are built from its own strokes (ADR 0059), the hooked
   and open ones are Gentium's shapes fitted into it (ADR 0070). */
$serif = array_values(array_filter($ff, fn($f) => $f[1] === 'Cormorant Garamond' && str_starts_with($f[4], 'AfricaSerif-')));
$serifW = array_map(fn($f) => $f[2] . ' ' . $f[3] . ' ' . $f[4], $serif);
sort($serifW);
ck('fonts: each Cormorant weight has its own Africa file, built from that weight',
   $serifW === ['italic 500 AfricaSerif-500-italic.woff2', 'normal 400 AfricaSerif-400.woff2', 'normal 500 AfricaSerif-500.woff2', 'normal 600 AfricaSerif-600.woff2', 'normal 700 AfricaSerif-700.woff2']);
$needSerif = ['ɓ' => 0x0253, 'ɗ' => 0x0257, 'ƙ' => 0x0199, 'ƴ' => 0x01B4, 'ɛ' => 0x025B, 'ɔ' => 0x0254, 'ǝ' => 0x01DD, 'ə' => 0x0259, 'ɖ' => 0x0256, 'ɣ' => 0x0263, 'ʋ' => 0x028B, 'ɲ' => 0x0272, 'ʃ' => 0x0283, 'ʒ' => 0x0292, 'ʔ' => 0x0294, 'ḓ' => 0x1E13, 'ḽ' => 0x1E3D, 'ṱ' => 0x1E71,
              'Ɓ' => 0x0181, 'Ɗ' => 0x018A, 'Ƙ' => 0x0198, 'Ƴ' => 0x01B3, 'Ɛ' => 0x0190, 'Ɔ' => 0x0186, 'Ǝ' => 0x018E, 'Ə' => 0x018F, 'Ɖ' => 0x0189, 'Ƒ' => 0x0191, 'Ɣ' => 0x0194, 'Ʋ' => 0x01B2, 'Ɲ' => 0x019D, 'Ḓ' => 0x1E12,
              'ɍ (Kanuri)' => 0x024D, 'Ɍ' => 0x024C, 'ɵ (Igbo)' => 0x0275, 'Ɵ' => 0x019F,
              'acute tone' => 0x0301, 'grave tone' => 0x0300, 'circumflex' => 0x0302, 'nasal tilde' => 0x0303, 'caron' => 0x030C, 'line below' => 0x0329];
$serifGaps = [];
foreach ($serif as $f) foreach ($needSerif as $ch => $cp) if (!$covers($f[5], $cp)) $serifGaps[] = "$ch@{$f[3]}{$f[2]}";
ck('fonts: every Africa serif file carries the letters Hausa, Fulfulde, Ewe, Twi, Kanuri and Venda need' . ($serifGaps ? ' (missing: ' . implode(' ', array_slice($serifGaps, 0, 8)) . ')' : ''), $serif !== [] && $serifGaps === []);
/* The letters are made in the designer's Glyphs sources from his own strokes,
   one layer per master, and compiled with fontmake (ADR 0059) - never patched
   onto finished fonts. */
$ca = (string) @file_get_contents("$r/tools/fonts/cormorant_africa.py");
$bc = (string) @file_get_contents("$r/tools/fonts/build_cormorant.py");
$st = (string) @file_get_contents("$r/tools/fonts/strokes.py");
ck('fonts: the letters are added to Cormorant\'s Glyphs sources, in every master, and the masters must stay compatible',
   str_contains($ca, 'for m in font.masters') && str_contains($ca, "masters differ") && str_contains($ca, 'GSLayer()'));
ck('fonts: they are made from the designer\'s own strokes (f\'s arch, j\'s tail, Ŋ\'s tail, ɨ\'s bar), not drawn over a finished font',
   str_contains($ca, "M.tallest('f')") && str_contains($ca, "M.paths('jdotless')") && str_contains($ca, "M.flat('Eng')") && str_contains($ca, "with_bar('r', 'istroke')")
   && !preg_match('/pathops|booleanOperations/', $bc . $ca . $st) && !is_file("$r/tools/fonts/build_africa_serif.py"));
ck('fonts: the sources are fetched from upstream and pinned by checksum, and fontmake compiles every site weight',
   str_contains($bc, "UPSTREAM = 'https://raw.githubusercontent.com/CatharsisFonts/Cormorant/") && str_contains($bc, 'hashlib.sha256') && str_contains($bc, "'fontmake', '-g'")
   && str_contains($bc, "'500-italic': ('Cormorant-Italic.glyphs', 'Cormorant Garamond Medium Italic'"));
ck('fonts: tone marks reach every new letter through anchors the letters carry (mark features built by fontmake)',
   str_contains($ca, 'layer.anchors.append(a)') && str_contains($ca, "('verticallinebelowcomb', 0x0329, line_below)") && str_contains($ca, "g.category, g.subCategory = 'Mark', 'Nonspacing'"));
ck('fonts: a stroke is opened on its own edges and spliced, curves split where they cross, not cut by boolean shapes',
   str_contains($st, 'def splice(') && str_contains($st, 'de Casteljau') && !str_contains($st, 'import pathops'));
ck('fonts: the Africa file\'s letters are read from fonts.css, so the CSS and the font cannot disagree',
   str_contains($bc, "'AfricaSerif-400.woff2' in block") && str_contains($bc, 'fonts.css sends'));
ck('fonts: the serif is Cormorant: the site serves no Gentium file and names none in CSS', !preg_match('/Gentium/i', $fc) && !glob("$r/assets/site/fonts/Gentium*") && !is_file("$r/assets/site/fonts/africa/AfricaSerif-400-italic.woff2")
   && str_contains((string) file_get_contents("$r/assets/site/tokens.css"), "--afg-font-display:  'Cormorant Garamond',"));
/* ADR 0070: 28 letters are Gentium's shapes, fitted to Cormorant and thinned to its weight. */
$ag = (string) @file_get_contents("$r/tools/fonts/africa_from_gentium.py");
$fromG = ['ɓ', 'Ɓ', 'ɗ', 'Ɗ', 'ɖ', 'Ɖ', 'ƙ', 'Ƙ', 'ƴ', 'Ƴ', 'ɛ', 'Ɛ', 'ɣ', 'Ɣ', 'ɲ', 'Ɲ', 'ʋ', 'Ʋ', 'ʒ', 'Ʒ', 'ʃ', 'ʔ', 'ɦ', 'Ɍ', 'ɍ', 'Ƒ', 'Ɵ', 'ɵ'];
ck('fonts: the hooked and open letters are taken from Gentium, each through a base letter both fonts share',
   array_reduce($fromG, fn($ok, $c) => $ok && preg_match("/'$c': '[A-Za-z?]'/u", $ag), true) && !preg_match("/'[ɔƆǝƎ]': '/u", $ag));
ck('fonts: they are fitted zone by zone (descender, x-height, cap, ascender) and their mark anchors move with them',
   str_contains($ag, 'def piecewise(') && str_contains($ag, "'desc'") && str_contains($ag, "'asc'") && str_contains($ag, 'set_anchors(C.f, name, moved)'));
ck('fonts: they are thinned to Cormorant\'s stem and hairline, measured per weight from both fonts',
   str_contains($ag, 'inset, squash, m = thinning(C, G)') && str_contains($ag, "for d, sq in amount[ch]:\n            glyph = thin(glyph, C.f, d, sq)")
   && str_contains($ag, "fit(G, C, 'l', ruler='l')") && str_contains($ag, "fit(G, C, 'e', ruler='e')") && str_contains($ag, 'pathops.PathOp.DIFFERENCE'));
/* P62: each letter weighs what Gentium's design asks for next to Cormorant's base letter,
   never thinner than Cormorant's hairline, and parts thinning cuts apart are joined again. */
ck('fonts: each letter is thinned to its own weight: Cormorant\'s base letter times Gentium\'s own ratio to that base',
   str_contains($ag, "amount[ch] = calibrate(G, C, ch, glyph, inset, squash, m['C'][1])") && str_contains($ag, 'target = weight(_polys_gs(C.gs, C.name(base))) * ratio')
   && str_contains($ag, 'return 2 * abs(area) / length') && str_contains($ag, 'k = amount(glyph, inset, SIDEWAYS)'));
ck('fonts: the build measures the finished letters and stops if they drift heavy (median within 5%, none over +25%)',
   str_contains($ag, 'MEDIAN_OFF, WORST_HEAVY = 0.05, 0.25') && str_contains($ag, "bad += verify(w)") && str_contains($ag, "raise SystemExit('Weight check failed:"));
ck('fonts: no stroke is thinned below Cormorant\'s hairline, nor any letter cut into pieces Gentium keeps whole',
   str_contains($ag, 'parts(thin(t, C.f, hair / 2, 1.0)) <= max(whole, narrow)') && str_contains($ag, 'if parts(t) == whole and') && str_contains($ag, 'k *= 0.92'));
ck('fonts: a joint thinning cuts (ƙ\'s arm on its stem) is joined again with a smooth bracket',
   str_contains($ag, 'out = _rejoin(path, out, inset * 3)') && str_contains($ag, 'closed = _grow(_grow(after, reach), reach, out=False)'));
ck('fonts: the full Cormorant build runs the adaptation last, from SIL\'s files kept in the repo',
   str_contains($bc, "import africa_from_gentium\n    africa_from_gentium.main()") && strrpos($bc, 'africa_from_gentium.main()') > strrpos($bc, "afr.save(")
   && is_file("$r/tools/fonts/src/GentiumBookPlus-Regular.ttf") && is_file("$r/tools/fonts/src/GentiumBookPlus-Bold.ttf") && is_file("$r/tools/fonts/src/GentiumBookPlus-Italic.ttf"));
$sil = mb_convert_encoding('adapted from Gentium Book Plus, Copyright (c) 2003-2022 SIL International', 'UTF-16BE', 'UTF-8');
$unc = [];
foreach (['400', '500', '600', '700', '500-italic'] as $w) if (!str_contains((string) @file_get_contents("$r/assets/site/fonts/CormorantGaramond-$w.ttf"), $sil)) $unc[] = $w;
ck('fonts: every Cormorant TTF credits SIL in its copyright line' . ($unc ? ' (missing: ' . implode(', ', $unc) . ')' : ''), $unc === [] && str_contains($ag, 'credit(afr)'));
ck('fonts: the Africa serif and the core files are rebuilt by one script in the repo', str_contains($bc, "AFRICA_FAMILY = 'Cormorant Garamond Africa'") && str_contains($bc, "f'CormorantGaramond-{w}.ttf'") && is_file("$r/tools/fonts/cormorant-coverage.json"));
/* The files themselves: every weight's TTF (read by dompdf and GD) and its Africa
   woff2 really hold the letters, with the marks as marks. */
$fontHas = static function (string $path, array $cps): array {
    $d = (string) @file_get_contents($path);
    if ($d === '' || substr($d, 0, 4) !== "\x00\x01\x00\x00") return ['unreadable'];
    $n = unpack('n', substr($d, 4, 2))[1]; $cmapOff = null;
    for ($i = 0; $i < $n; $i++) { $rec = substr($d, 12 + 16 * $i, 16); if (substr($rec, 0, 4) === 'cmap') $cmapOff = unpack('N', substr($rec, 8, 4))[1]; }
    if ($cmapOff === null) return ['no cmap'];
    $have = []; $nt = unpack('n', substr($d, $cmapOff + 2, 2))[1];
    for ($i = 0; $i < $nt; $i++) {
        [$pid, $eid, $off] = array_values(unpack('npid/neid/Noff', substr($d, $cmapOff + 4 + 8 * $i, 8)));
        $t = $cmapOff + $off; $fmt = unpack('n', substr($d, $t, 2))[1];
        if ($fmt === 12) { $g = unpack('N', substr($d, $t + 12, 4))[1]; for ($k = 0; $k < $g; $k++) { [$a, $b] = array_values(unpack('Na/Nb', substr($d, $t + 16 + 12 * $k, 8))); foreach ($cps as $cp) if ($cp >= $a && $cp <= $b) $have[$cp] = true; } }
        if ($fmt === 4) { $seg = unpack('n', substr($d, $t + 6, 2))[1] / 2; for ($k = 0; $k < $seg; $k++) { $end = unpack('n', substr($d, $t + 14 + 2 * $k, 2))[1]; $st0 = unpack('n', substr($d, $t + 16 + 2 * $seg + 2 * $k, 2))[1]; foreach ($cps as $cp) if ($cp >= $st0 && $cp <= $end) $have[$cp] = true; } }
    }
    return array_values(array_map(fn($c) => sprintf('%04X', $c), array_filter($cps, fn($c) => !isset($have[$c]))));
};
$ttfGaps = [];
foreach (['400', '500', '600', '700', '500-italic'] as $w) foreach ($fontHas("$r/assets/site/fonts/CormorantGaramond-$w.ttf", array_values($needSerif)) as $g) $ttfGaps[] = "$g@$w";
ck('fonts: every Cormorant TTF (the PDF and image renderers read these) carries every letter' . ($ttfGaps ? ' (missing: ' . implode(' ', array_slice($ttfGaps, 0, 8)) . ')' : ''), $ttfGaps === []);

/* Source Sans 3 reserves "Source": the web subsets the site serves are renamed (ADR 0058). */
ck('fonts: the site serves no Source Sans subset under its reserved name',
   !preg_match('#/fonts/SourceSans3-\d+\.woff2#', $fc) && !glob("$r/assets/site/fonts/SourceSans3-*.woff2"));
$avs = [];
foreach ([300, 400, 500, 600, 700, 800] as $w) if (!str_contains($fc, "/assets/site/fonts/AfrovanguardSans-$w.woff2') format('woff2'), url('/assets/site/fonts/SourceSans3-$w.ttf')") || !is_file("$r/assets/site/fonts/AfrovanguardSans-$w.woff2")) $avs[] = $w;
ck('fonts: each weight is the renamed subset first, Adobe\'s unmodified TTF second' . ($avs ? ' (wrong: ' . implode(', ', $avs) . ')' : ''), $avs === []);
$bss = (string) @file_get_contents("$r/tools/fonts/build_sans_subsets.py");
ck('fonts: the renamed subsets are rebuilt by a script in the repo', str_contains($bss, "FAMILY = 'Afrovanguard Sans'") && str_contains($bss, "SourceSans3-{weight}.ttf"));
$lic = static fn(string $n): string => (string) @file_get_contents("$r/assets/site/fonts/licenses/$n");
ck('fonts: Cormorant Garamond\'s licence and copyright are shipped', str_contains($lic('cormorant-garamond-OFL.txt'), 'Copyright 2015 The Cormorant Project Authors') && str_contains($lic('cormorant-garamond-OFL.txt'), 'SIL OPEN FONT LICENSE Version 1.1'));
ck('fonts: Source Sans 3\'s licence names the reserved name and the rename', str_contains($lic('source-sans-3-OFL.txt'), 'Reserved Font Name') && str_contains($lic('source-sans-3-OFL.txt'), 'renamed "Afrovanguard Sans"') && str_contains($lic('source-sans-3-OFL.txt'), 'SIL OPEN FONT LICENSE Version 1.1'));
ck('fonts: the Africa notice says how its serif was made, and credits SIL for Gentium\'s letters', str_contains($lic('africa-fonts-OFL.txt'), 'own strokes') && str_contains($lic('africa-fonts-OFL.txt'), 'adapted from') && str_contains($lic('africa-fonts-OFL.txt'), 'Copyright (c) 2003-2022 SIL International')
   && str_contains($lic('gentium-book-plus-OFL.txt'), 'SIL OPEN FONT LICENSE Version 1.1') && str_contains($lic('gentium-book-plus-OFL.txt'), 'The site serves no Gentium file'));
ck('fonts: the script is named on the page for the style rules', str_contains($js, "var SCRIPT = { am: 'ethi', ti: 'ethi', ber: 'tfng', ar: 'arab' };") && str_contains($js, "root.setAttribute('data-av-script', SCRIPT[code] || 'latn');"));
ck('fonts: no letter-spacing in Arabic, no faked italics in Arabic, Ge\'ez or Tifinagh',
   str_contains($css, 'html[data-av-script="arab"] body *{letter-spacing:0!important}') && str_contains($css, 'html[data-av-script="arab"],html[data-av-script="ethi"],html[data-av-script="tfng"]{font-synthesis:none}'));
ck('fonts: the seal keeps its gap in right-to-left', str_contains((string) file_get_contents("$r/assets/site/avh.css"), '.avh-brand img{width:40px;height:40px;margin-inline-end:12px;'));
/* Avatar initials are letters, not words: Google once turned "EO" into a line of Ge'ez that burst its circle. */
preg_match('~var INITIALS = (/.+?/);~', $js, $im);
$initRe = isset($im[1]) ? '~' . trim($im[1], '/') . '~' : '~^$~';
ck('translate: avatar initials (EO, NM, A, J.K.) are kept as written', ($im[1] ?? '') !== '' && preg_match($initRe, 'EO') && preg_match($initRe, ' NM ') && preg_match($initRe, 'A') && preg_match($initRe, 'J.K.'));
ck('translate: but ordinary words and sentences still translate', !preg_match($initRe, 'Home') && !preg_match($initRe, 'About us') && !preg_match($initRe, 'PROJECTS'));
ck('translate: a kept initial\'s holder is marked for Google', str_contains($js, "      if (INITIALS.test(n.nodeValue) && n.parentNode") && str_contains($js, "n.parentNode.classList.add('notranslate'); n.parentNode.setAttribute('translate', 'no'); continue;"));
