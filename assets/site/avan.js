/* /anthem/ — words that follow the recording, the full-screen view, and the
 * timing tool (?timing=1).
 *
 * On the page (when the recording has timings, data-avan-times):
 *   - each line becomes a button: press it to jump there and play;
 *   - the line being sung gets aria-current and is lit; once the song has
 *     started (.is-running) sung lines dim — before that every line is bright;
 *   - the part being sung (Verse 1, Chorus…) is marked in the player's chips;
 *   - the page keeps the current line in view until the reader scrolls
 *     themselves; "Back to the current line" resumes following.
 *   Nothing is announced on the page as lines change: the words stay a plain
 *   list a screen reader can read at its own pace.
 *
 * Full-screen view (a <dialog>): one line at a time, large, for a projector or
 * a shared screen, with the next line smaller below it. Anthem or creed.
 *   - During the instrumental opening it says so, counts down to the first
 *     sung line, and four lead-in dots go out over the last four seconds.
 *   - Line-end commas and full stops are left off on the big screen (the line
 *     break does that job); the page keeps the words exactly.
 *   - Song on: the recording plays and the words follow it, the current line
 *     filling as it is sung. Moving to another line moves the song there.
 *   - Song off (or no recording, or the creed): the person at the front moves
 *     line by line. Turning the song back on picks it up at the line on screen.
 *   Keys: → / Space next (or play/pause with the song on), ← previous,
 *   S song on/off, A anthem, C creed, F fill screen, Esc close.
 *   The screen is kept awake while the view is open, where the browser allows.
 *
 * Timing tool: marks the start of each line while the recording plays and
 * writes an LRC file to copy (lib/Anthem.php reads it). Its marks drive the
 * words live, so the result can be checked straight away.
 */
(function () {
  'use strict';
  var root = document.querySelector('[data-avan]');
  if (!root) return;

  var audio = root.querySelector('[data-avan-audio]');
  var lines = [].slice.call(root.querySelectorAll('[data-avan-line]'));
  var parts = [].slice.call(root.querySelectorAll('.avan-parts a'));
  var resume = root.querySelector('[data-avan-resume]');
  var mq = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
  var times = null, current = -1, follow = true, enhanced = false;
  var stage = null; /* set below */

  try { times = JSON.parse(root.getAttribute('data-avan-times') || 'null'); } catch (e) { times = null; }

  function text(el) { return (el.textContent || '').replace(/\s+/g, ' ').trim(); }
  function smooth() { return mq.matches ? 'auto' : 'smooth'; }
  function play() { if (!audio) return; var p = audio.play(); if (p && p.catch) p.catch(function () {}); }

  /* The line sung at time t (binary search), or -1 before the first. */
  function lineAt(t) {
    if (!times || !times.length || t < times[0]) return -1;
    var lo = 0, hi = times.length - 1;
    while (lo < hi) { var mid = (lo + hi + 1) >> 1; if (times[mid] <= t) lo = mid; else hi = mid - 1; }
    return lo;
  }
  /* How far through line i the song is, 0–1. The last line runs to the end, at most 6 s. */
  function progress(i, t) {
    if (!times || i < 0) return 1;
    var end = i + 1 < times.length ? times[i + 1] : Math.min(times[i] + 6, (audio && audio.duration) || times[i] + 6);
    var d = Math.max(0.3, (end - times[i]) * 0.85); /* fill a little early, as the words land */
    return Math.max(0, Math.min(1, (t - times[i]) / d));
  }

  /* ── The words on the page ───────────────────────────────────── */
  function enhance() {
    if (enhanced) return;
    enhanced = true;
    lines.forEach(function (li, i) {
      var span = li.firstElementChild;
      var b = document.createElement('button');
      b.type = 'button';
      b.textContent = span.textContent;
      b.addEventListener('click', function () {
        if (!audio || !times || times[i] == null) return;
        audio.currentTime = times[i];
        follow = true;
        if (resume) resume.hidden = true;
        play();
        paint(true);
      });
      li.replaceChild(b, span);
    });
    root.classList.add('is-synced');
  }

  function inView(el) {
    var r = el.getBoundingClientRect(), h = window.innerHeight || document.documentElement.clientHeight;
    return r.top >= h * 0.2 && r.bottom <= h * 0.8;
  }

  function paint(force) {
    if (!audio || !times) return;
    var i = lineAt(audio.currentTime);
    if (stage) stage.onTime(i, audio.currentTime);
    root.classList.toggle('is-running', audio.currentTime > 0.05 || !audio.paused);
    if (i === current && !force) return;
    current = i;
    var part = i >= 0 ? lines[i].closest('.avan-sec') : null;
    parts.forEach(function (a) {
      var on = !!part && a.getAttribute('href') === '#' + part.id;
      a.classList.toggle('is-on', on);
      if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
    });
    lines.forEach(function (li, k) {
      if (k === i) li.setAttribute('aria-current', 'true'); else li.removeAttribute('aria-current');
      li.classList.toggle('is-past', i >= 0 && k < i);
    });
    if (i >= 0 && follow && !audio.paused && !(stage && stage.open()) && !inView(lines[i])) {
      lines[i].scrollIntoView({ block: 'center', behavior: smooth() });
    }
  }

  /* The reader takes over scrolling: stop following until they ask. */
  function userScrolled() {
    if (!times || !audio || audio.paused || !follow || (stage && stage.open())) return;
    follow = false;
    if (resume) resume.hidden = false;
  }
  ['wheel', 'touchmove'].forEach(function (ev) { window.addEventListener(ev, userScrolled, { passive: true }); });
  window.addEventListener('keydown', function (e) {
    if (['PageUp', 'PageDown', 'Home', 'End', 'ArrowUp', 'ArrowDown', ' '].indexOf(e.key) < 0) return;
    var t = e.target && e.target.tagName;
    if (t === 'INPUT' || t === 'TEXTAREA' || t === 'BUTTON' || t === 'AUDIO' || t === 'SELECT') return;
    userScrolled();
  });
  if (resume) resume.addEventListener('click', function () {
    follow = true; resume.hidden = true;
    if (current >= 0) lines[current].scrollIntoView({ block: 'center', behavior: smooth() });
  });

  var raf = window.requestAnimationFrame || function (f) { return setTimeout(f, 50); };
  function bind() {
    if (!audio || audio.__avan) return;
    audio.__avan = true;
    ['timeupdate', 'seeked', 'play', 'loadedmetadata'].forEach(function (ev) { audio.addEventListener(ev, function () { paint(false); }); });
    ['play', 'pause', 'ended'].forEach(function (ev) { audio.addEventListener(ev, function () { if (stage) stage.onPlayState(); }); });
    audio.addEventListener('pause', function () { if (resume) resume.hidden = true; follow = true; });
    /* timeupdate comes about 4 times a second; while playing, check each frame so lines land on the beat. */
    (function tick() { if (!audio.paused) paint(false); raf(tick); })();
  }

  if (times && audio) { enhance(); bind(); paint(true); }

  /* ── Full-screen view ─────────────────────────────────────────── */
  var dlg = document.querySelector('[data-avan-stage]');
  var opener = document.querySelector('[data-avan-open]');
  if (dlg && opener && typeof dlg.showModal === 'function') {
    stage = (function () {
      var q = function (s) { return dlg.querySelector(s); };
      var elLabel = q('[data-stage-label]'), elCur = q('[data-stage-cur]'), elNext = q('[data-stage-next]');
      var elCount = q('[data-stage-count]'), elDots = q('[data-stage-dots]'), dots = [].slice.call(elDots.children);
      var elBar = q('[data-stage-progress]'), elLines = q('.avan-stage-lines');
      var bPlay = q('[data-stage-play]'), bSong = q('[data-stage-song]'), bFs = q('[data-stage-fs]');
      var bBack = q('[data-stage-back]'), bFwd = q('[data-stage-fwd]'), bClose = q('[data-stage-close]'), keys = q('[data-stage-keys]');
      var segs = [].slice.call(dlg.querySelectorAll('[data-stage-show]'));

      var sets = {
        anthem: lines.map(function (li) {
          var sec = li.closest('.avan-sec');
          var h = sec && sec.querySelector('.avan-sec-label');
          return { text: text(li), label: h ? text(h) : '', chorus: !!(sec && sec.classList.contains('avan-sec--chorus')) };
        }),
        creed: [].slice.call(document.querySelectorAll('#creed li')).map(function (li) {
          var t = document.querySelector('#creed .avan-eyebrow');
          return { text: text(li), label: t ? text(t) : 'The Creed', chorus: false };
        })
      };
      var show = 'anthem', idx = 0, songOn = !!audio, lock = null, idleT = 0, lastP = -1;

      function synced() { return show === 'anthem' && songOn && !!audio && !!times; }
      /* On the big screen a line ends without its comma or full stop: the line break says it. */
      function big(t) { return String(t || '').replace(/[,.;:]+$/, ''); }
      function mmss(s) { s = Math.max(0, Math.ceil(s)); return Math.floor(s / 60) + ':' + (s % 60 < 10 ? '0' : '') + (s % 60); }
      /* The instrumental opening: before the first sung line, with the song on and timed. */
      function opening(t) {
        var on = synced() && lineAt(t) < 0;
        dlg.classList.toggle('is-opening', on);
        elCount.hidden = !on; elDots.hidden = !on;
        if (!on) return false;
        var left = times[0] - t;
        elLabel.textContent = 'Instrumental opening';
        elCount.innerHTML = '';
        elCount.appendChild(document.createTextNode('Singing starts in '));
        var b = document.createElement('b'); b.textContent = mmss(left); elCount.appendChild(b);
        dots.forEach(function (d, k) { d.classList.toggle('is-on', left > k); });
        return true;
      }
      function playing() { return !!audio && !audio.paused && !audio.ended; }

      function render(step) {
        var set = sets[show], it = set[idx] || { text: '', label: '' };
        var nx = set[idx + 1];
        elLabel.textContent = it.label;
        if (audio) opening(audio.currentTime); else { elCount.hidden = true; elDots.hidden = true; }
        elCur.textContent = big(it.text);
        elNext.textContent = nx ? big(nx.text) : '';
        dlg.classList.toggle('is-creed', show === 'creed');
        if (!synced()) { elCur.style.setProperty('--p', '1'); elBar.style.width = (set.length ? ((idx + 1) / set.length) * 100 : 0) + '%'; }
        if (step && !mq.matches) { elLines.classList.remove('is-step'); void elLines.offsetWidth; elLines.classList.add('is-step'); }
        controls();
      }

      function controls() {
        segs.forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-stage-show') === show)); });
        var canSong = !!audio && show === 'anthem';
        bSong.disabled = !canSong;
        bSong.classList.toggle('is-off', !(canSong && songOn));
        bSong.textContent = !audio ? 'Song coming soon' : show === 'creed' ? 'No song for the creed' : songOn ? 'Turn song off' : 'Turn song on';
        if (canSong && songOn) {
          bPlay.disabled = false;
          bPlay.textContent = playing() ? 'Pause song' : (audio.currentTime > 0.5 && !audio.ended ? 'Resume song' : 'Play song');
        } else {
          bPlay.disabled = idx >= sets[show].length - 1;
          bPlay.textContent = 'Next line';
        }
        bBack.disabled = idx <= 0;
        bFwd.disabled = idx >= sets[show].length - 1;
        bFs.hidden = !(document.fullscreenEnabled || document.webkitFullscreenEnabled);
        bFs.textContent = (document.fullscreenElement || document.webkitFullscreenElement) ? 'Leave full screen' : 'Fill the screen';
        keys.textContent = (canSong && songOn ? 'Space play or pause · → next line · ' : 'Space or → next line · ') + '← previous · '
          + (audio ? 'S song on or off · ' : '') + 'A anthem · C creed · Esc close';
      }

      function go(i) {
        var set = sets[show];
        i = Math.max(0, Math.min(set.length - 1, i));
        if (synced() && times[i] != null) {
          audio.currentTime = times[i] + 0.01;
          if (!playing()) { idx = i; render(true); }
          return; /* the song moves; onTime follows */
        }
        if (i !== idx) { idx = i; render(true); }
      }

      function setShow(s) {
        if (s === show) return;
        show = s; idx = 0;
        if (s === 'creed' && playing()) audio.pause();
        if (s === 'anthem' && synced()) { var i = lineAt(audio.currentTime); idx = i < 0 ? 0 : i; }
        render(true);
      }

      function setSong(on) {
        if (!audio || show !== 'anthem') return;
        songOn = on;
        if (!on) { if (playing()) audio.pause(); }
        else if (times && times[idx] != null) {
          /* Pick the song up where the words are; from the top if the words are still at the start. */
          audio.currentTime = idx === 0 ? 0 : Math.max(0, times[idx] - 0.6);
          play();
        } else play();
        render(false);
      }

      function primary() {
        if (show === 'anthem' && songOn && audio) { if (playing()) audio.pause(); else { if (audio.ended) audio.currentTime = 0; play(); } }
        else go(idx + 1);
      }

      function fill() {
        var fs = document.fullscreenElement || document.webkitFullscreenElement;
        if (fs) { (document.exitFullscreen || document.webkitExitFullscreen).call(document); return; }
        var req = dlg.requestFullscreen || dlg.webkitRequestFullscreen;
        if (req) { var p = req.call(dlg); if (p && p.catch) p.catch(function () {}); }
      }
      document.addEventListener('fullscreenchange', controls);
      document.addEventListener('webkitfullscreenchange', controls);

      function wake() {
        try { if (navigator.wakeLock && !lock) navigator.wakeLock.request('screen').then(function (l) { lock = l; l.addEventListener('release', function () { lock = null; }); }, function () {}); } catch (e) {}
      }
      document.addEventListener('visibilitychange', function () { if (dlg.open && document.visibilityState === 'visible') wake(); });

      /* Controls fade while the song plays and nothing moves; any movement brings them back. */
      function poke() {
        dlg.classList.remove('is-idle');
        clearTimeout(idleT);
        idleT = setTimeout(function () { if (dlg.open && playing() && !dlg.querySelector('.avan-stage-foot:focus-within')) dlg.classList.add('is-idle'); }, 3500);
      }
      ['mousemove', 'pointerdown', 'keydown', 'touchstart'].forEach(function (ev) { dlg.addEventListener(ev, poke, { passive: true }); });

      dlg.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        var tag = e.target && e.target.tagName, k = e.key;
        if ((k === ' ' || k === 'Enter') && tag === 'BUTTON') return; /* let the focused button act */
        if (k === 'ArrowRight' || k === 'PageDown') { e.preventDefault(); go(idx + 1); }
        else if (k === 'ArrowLeft' || k === 'PageUp') { e.preventDefault(); go(idx - 1); }
        else if (k === ' ') { e.preventDefault(); primary(); }
        else if (k === 'Home') { e.preventDefault(); go(0); }
        else if (k === 'End') { e.preventDefault(); go(sets[show].length - 1); }
        else if (k === 's' || k === 'S') { e.preventDefault(); setSong(!songOn); }
        else if (k === 'a' || k === 'A') { e.preventDefault(); setShow('anthem'); }
        else if (k === 'c' || k === 'C') { e.preventDefault(); setShow('creed'); }
        else if (k === 'f' || k === 'F') { e.preventDefault(); fill(); }
      });

      bPlay.addEventListener('click', primary);
      bBack.addEventListener('click', function () { go(idx - 1); });
      bFwd.addEventListener('click', function () { go(idx + 1); });
      bSong.addEventListener('click', function () { setSong(!songOn); });
      bFs.addEventListener('click', fill);
      bClose.addEventListener('click', function () { dlg.close(); });
      segs.forEach(function (b) { b.addEventListener('click', function () { setShow(b.getAttribute('data-stage-show')); }); });
      /* Tapping the words moves on: handy on a tablet at the front. */
      elLines.addEventListener('click', function () { if (!synced()) go(idx + 1); });

      dlg.addEventListener('close', function () {
        if (document.fullscreenElement || document.webkitFullscreenElement) (document.exitFullscreen || document.webkitExitFullscreen).call(document);
        if (lock) { lock.release(); lock = null; }
        clearTimeout(idleT); dlg.classList.remove('is-idle');
        opener.focus();
      });

      opener.hidden = false;
      var note = document.querySelector('[data-avan-open-note]');
      if (note) note.hidden = false;
      opener.addEventListener('click', function () {
        if (synced()) { var i = lineAt(audio.currentTime); idx = i < 0 ? 0 : i; }
        render(false);
        dlg.showModal();
        fill(); wake(); poke();
        bPlay.focus();
      });

      return {
        open: function () { return dlg.open; },
        onPlayState: function () { if (dlg.open) { controls(); poke(); } },
        onTime: function (i, t) {
          if (!dlg.open || !synced()) return;
          var j = i < 0 ? 0 : i;
          if (j !== idx) { idx = j; lastP = -1; render(true); }
          if (!opening(t)) elLabel.textContent = (sets.anthem[idx] || {}).label || '';
          var p = i < 0 ? 0 : progress(i, t);
          if (Math.abs(p - lastP) > 0.004) { elCur.style.setProperty('--p', p.toFixed(3)); lastP = p; }
          if (audio.duration) elBar.style.width = (t / audio.duration) * 100 + '%';
        },
        retime: function () { if (dlg.open) render(false); }
      };
    })();
    if (/[?&]view=full(&|$)/.test(location.search)) {
      /* A link can open the view; filling the screen still needs a press (browsers require one). */
      opener.click();
    }
  }

  /* ── Timing tool ─────────────────────────────────────────────── */
  var timer = root.querySelector('[data-avan-timer]');
  if (!timer) return;
  var start = timer.querySelector('[data-avan-start]');
  var mark = timer.querySelector('[data-avan-mark]');
  var undo = timer.querySelector('[data-avan-undo]');
  var out = timer.querySelector('[data-avan-lrc]');
  var next = timer.querySelector('[data-avan-next]');
  var copy = timer.querySelector('[data-avan-copy]');
  var copied = timer.querySelector('[data-avan-copied]');
  var file = timer.querySelector('[data-avan-file]');
  var marks = [];

  function words(i) { return lines[i] ? text(lines[i]) : ''; }
  function stamp(t) {
    var m = Math.floor(t / 60), s = t - m * 60;
    return '[' + (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s.toFixed(2) + ']';
  }
  function render() {
    out.value = marks.map(function (t, i) { return stamp(t) + words(i); }).join('\n');
    next.textContent = marks.length < lines.length
      ? 'Next: “' + words(marks.length) + '” (' + (marks.length + 1) + ' of ' + lines.length + ')'
      : 'All ' + lines.length + ' lines are marked. Copy the timing file below.';
    mark.disabled = !audio || marks.length >= lines.length;
    undo.disabled = marks.length === 0;
    times = marks.length ? marks.slice() : null;
    if (times) { enhance(); bind(); paint(true); }
    if (stage) stage.retime();
  }
  function doMark() {
    if (!audio || marks.length >= lines.length) return;
    var t = Math.round(audio.currentTime * 100) / 100;
    if (marks.length && t <= marks[marks.length - 1]) return;
    marks.push(t);
    render();
  }

  if (file) file.addEventListener('change', function () {
    var f = file.files && file.files[0];
    if (!f) return;
    if (!audio) {
      audio = document.createElement('audio');
      audio.controls = true;
      audio.className = 'avan-audio';
      audio.setAttribute('data-avan-audio', '');
      timer.insertBefore(audio, next);
    }
    audio.src = URL.createObjectURL(f);
    audio.__avan = false; bind();
    marks = []; render();
  });
  start.addEventListener('click', function () {
    if (!audio) { next.textContent = 'Choose the recording first.'; return; }
    marks = []; audio.currentTime = 0; render();
    play();
    mark.focus();
  });
  mark.addEventListener('click', doMark);
  document.addEventListener('keydown', function (e) {
    if (stage && stage.open()) return;
    if ((e.key === 'm' || e.key === 'M') && !e.ctrlKey && !e.metaKey && !e.altKey && e.target.tagName !== 'TEXTAREA' && e.target.tagName !== 'INPUT') { e.preventDefault(); doMark(); }
  });
  undo.addEventListener('click', function () {
    marks.pop();
    if (audio) audio.currentTime = Math.max(0, (marks.length ? marks[marks.length - 1] : 0) - 0.5);
    render();
  });
  copy.addEventListener('click', function () {
    out.select();
    var done = function () { copied.textContent = 'Copied.'; };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(out.value).then(done, function () { document.execCommand('copy'); done(); });
    else { document.execCommand('copy'); done(); }
  });
  render();
})();
