<?php
/**
 * tests/busy.test.php — something is always seen to be happening (ADR 0119).
 *
 * assets/site/busy.js gives every action the same feedback: a spinner on the
 * button pressed (and no second press), a gold bar, "Still working…" after 8
 * seconds, plain words when the connection or the server fails, offline and
 * back online. What it DOES is checked in Chromium (tests/a11y/busy-ci.js);
 * this pins that every page loads it, so a new page cannot leave people guessing.
 */
declare(strict_types=1);

$bzSrc = static fn(string $f): string => (string) file_get_contents(AV_ROOT . '/' . $f);
$bzJs  = $bzSrc('assets/site/busy.js');

ck('busy: the shared head loads it before the token renewal, so the renewal wraps it and an upload carries a fresh token',
   ($p = strpos($bzSrc('lib/partials.php'), "/assets/site/busy.js")) !== false
   && $p < strpos($bzSrc('lib/partials.php'), 'csrf-renew.js'));

/* Every page that writes its own <head> loads it too, or is named here with the reason. */
$bzExempt = [
    '403.html' => 'error page: no actions', '404.html' => 'error page: no actions', '429.html' => 'error page: no actions',
    '500.html' => 'error page: no actions', '503.html' => 'error page: no actions',
    'assets/site/offline.html' => 'the offline page: nothing can be sent',
    'admin/api.php' => 'JSON, not a page', 'portal/volunteer.php' => 'its only HTML is the QR check-in result, built in a string',
    'card/print.php' => 'print sheet', 'card/print-a4.php' => 'print sheet', 'card/print-template.php' => 'print sheet',
    'give/poster.php' => 'print poster', 'give/embed.php' => 'embedded in other sites', 'IQ/embed.php' => 'embedded in other sites',
];
$bzMissing = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AV_ROOT, FilesystemIterator::SKIP_DOTS)) as $bzF) {
    $rel = ltrim(str_replace(AV_ROOT, '', $bzF->getPathname()), '/');
    if (!preg_match('/\.(php|html)$/', $rel) || preg_match('#^(\.git|vendor|node_modules|tests|lib|partials|db|tools|docs|dist|extensions|uploads)/#', $rel) || str_contains($rel, '/node_modules/')) continue;
    $h = (string) file_get_contents($bzF->getPathname());
    if (!str_contains($h, '</head>') || isset($bzExempt[$rel])) continue;
    $loads = preg_match('#<script src="(/assets/site/busy\.js|<\?= e\(av_asset\(\'/assets/site/busy\.js\'\)\) \?>)#', $h) === 1;
    $shared = str_ends_with($rel, '.php') && preg_match('/\brender_head\(\s*\[/', $h) === 1;
    if (!$loads && !$shared) $bzMissing[] = $rel;
}
ck('busy: every page with its own <head> loads it (' . implode(', ', array_slice($bzMissing, 0, 6)) . ')', $bzMissing === []);
ck('busy: every exemption still names a file that exists', array_filter(array_keys($bzExempt), static fn($f) => !is_file(AV_ROOT . '/' . $f)) === []);

ck('busy: only requests a person started count (background polling stays silent)',
   str_contains($bzJs, 'var mine = (now - gestureAt < GESTURE_MS) || (active > 0 && now - gestureAt < CHAIN_MS);')
   && str_contains($bzJs, "if (!mine || (init && init.avQuiet)) return orig.apply(this, arguments);"));
ck('busy: a second press on a waiting button is swallowed (no double save, no double payment)',
   str_contains($bzJs, "var b = e.target && e.target.closest && e.target.closest('[data-av-busy]');")
   && str_contains($bzJs, 'e.preventDefault(); e.stopImmediatePropagation(); return;'));
ck('busy: the request is passed on untouched (the page script still gets its answer)', str_contains($bzJs, "      p = orig.apply(this, arguments);") && str_contains($bzJs, "    return p;\n  }\n") && str_contains($bzJs, "    q.then(settle, settle);\n    return q;"));
ck('busy: a button its own script disabled keeps its own wording', str_contains($bzJs, 'var el = trigger && !trigger.disabled ? trigger : null'));
ck('busy: data-no-busy opts out', str_contains($bzJs, "el.closest('[data-no-busy]')"));
ck('busy: a fast answer shows nothing (no flicker)', str_contains($bzJs, 'SHOW_MS = 300'));
ck('busy: failures are said in plain words, as an alert', str_contains($bzJs, "We could not reach Afrovanguard. Check your connection and try again.")
   && str_contains($bzJs, "Something went wrong on our side. Please try again in a moment.") && str_contains($bzJs, "toast.setAttribute('role', bad ? 'alert' : 'status');"));
ck('busy: a cancelled request is not reported as a failure (a cancelled upload says so, calmly)', str_contains($bzJs, "if (err && err.name === 'AbortError') { if (err.avCancelled) showToast('Upload cancelled. Nothing was saved.', false, 4000); return; }"));
ck('busy: a form that answers with a download gives its button back (not an upload: that takes as long as it takes)', str_contains($bzJs, 'if (!ff.length) setTimeout(function () { if (held) release(by); stop(); }, FORM_MS);'));
ck('busy: it builds no markup from strings', !str_contains($bzJs, 'innerHTML'));
ck('busy: motion is slowed for people who ask for less', str_contains($bzJs, '@media (prefers-reduced-motion:reduce)'));
ck('busy: CI runs the browser check', str_contains($bzSrc('.github/workflows/ci.yml'), 'node busy-ci.js'));

/* What a page script left unsaid (ADR 0121); behaviour checked in tests/a11y/busy-ci.js. */
ck('unsaid: an {ok:false, error} reply is said only if the page did not put it on screen',
   str_contains($bzJs, "if (err && onScreen(err)) return;") && str_contains($bzJs, '}, 900);'));
ck('unsaid: alert() becomes the quiet note; the browser box only before the page is ready',
   str_contains($bzJs, 'window.alert = function (msg) {') && str_contains($bzJs, 'if (!toast || !t) return nativeAlert.call(window, msg);'));
ck('unsaid: confirm() is left alone (a question must still be answered)', !str_contains($bzJs, 'window.confirm ='));
ck('unsaid: signed out (401) and too many tries (429) are explained',
   str_contains($bzJs, "'You have been signed out. Sign in again, then try once more.'") && str_contains($bzJs, "'Too many tries just now. Wait a minute, then try again.'"));
ck('navigation: following a link runs the bar, not for a #section, a new tab, a download or a script that took it over',
   str_contains($bzJs, "if (u.pathname === location.pathname && u.search === location.search) return;")
   && str_contains($bzJs, "a.hasAttribute('download') || (a.target && a.target !== '_self')") && str_contains($bzJs, 'if (e.defaultPrevented) return;'));
ck('leaving: asks first while a save or an upload is still going',
   str_contains($bzJs, "if (writes > 0 || uploads.length) { e.preventDefault(); e.returnValue = ''; return ''; }")
   && str_contains($bzJs, "var write = !/^(GET|HEAD)$/i.test("));
ck('stuck: only "Loading…", only on screen, only after 4 quiet seconds, never while anything loads',
   str_contains($bzJs, 'var LOADING = /^Loading(…|\.\.\.)$/;') && str_contains($bzJs, 'if (inflight || document.hidden || !document.body) return;')
   && str_contains($bzJs, 'if (Date.now() - quietSince < 4000)') && str_contains($bzJs, 'if (!r.width || r.bottom < 0 || r.top > innerHeight) continue;'));
ck('stuck: the way out is a real button', str_contains($bzJs, "b.type = 'button'; b.className = 'av-busy-retry'; b.textContent = 'Reload page';"));
ck('stuck: every request is counted, the page\'s and the background\'s', str_contains($bzJs, "    inflight++;\n    var settle = function ()"));

$bzChat = $bzSrc('portal/chat-panel.js');
ck('chat: a message that did not send comes back into the box, never lost',
   str_contains($bzChat, "else giveBack(0); }).catch(function(){ giveBack(0); });") && str_contains($bzChat, "else giveBack(id); }).catch(function(){ giveBack(id); });"));
ck('chat: …without overwriting something typed since', str_contains($bzChat, 'function giveBack(editId){ if(mainRTE.getMarkdown().trim()) return;'));
