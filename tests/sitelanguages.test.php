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
$static = ['index.html', 'about.html', 'contact.html', 'donate.html', 'projects/index.html', '403.html', '404.html', '429.html', '500.html', '503.html', 'member.html'];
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
