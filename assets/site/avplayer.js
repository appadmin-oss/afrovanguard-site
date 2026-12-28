/* assets/site/avplayer.js — the Afrovanguard audio player (anthem page).
 *
 * Progressive: each <audio data-avp> keeps its native controls until this runs, so
 * without JavaScript the browser's own player still works. With it, the native
 * controls are hidden and the same <audio> element is driven by a quieter UI:
 * one round play button (a ring turns while it loads), a thin progress bar that
 * thickens under the finger or pointer, played time on the left and time left on
 * the right. Anything else listening to the element (the anthem's line-by-line
 * words, its full-screen view) keeps working, because the element is unchanged.
 *
 *   data-avp-title   the song's name (button labels, the phone's lock screen)
 *   data-avp-length  its length as "m:ss", shown before anything has loaded
 *   data-avp-art     artwork for the lock screen (optional)
 *
 * Only one plays at a time. The progress bar is a slider: arrow keys move 5
 * seconds, Page Up/Down 30, Home and End go to the start and the end.
 */
(function () {
  'use strict';
  var players = [];
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

  function fmt(s) {
    if (!isFinite(s) || s < 0) s = 0;
    s = Math.floor(s);
    return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
  }
  function spoken(s) {
    s = Math.max(0, Math.floor(s || 0));
    var m = Math.floor(s / 60), r = s % 60, out = [];
    if (m) out.push(m + (m === 1 ? ' minute' : ' minutes'));
    out.push(r + (r === 1 ? ' second' : ' seconds'));
    return out.join(' ');
  }
  function parseLen(t) {
    var m = /^(\d+):(\d{2})$/.exec(t || '');
    return m ? (+m[1]) * 60 + (+m[2]) : 0;
  }
  function el(tag, cls, attrs) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (attrs) for (var k in attrs) e.setAttribute(k, attrs[k]);
    return e;
  }
  var ICON = {
    play: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 5.2v13.6a1 1 0 0 0 1.5.86l11.1-6.8a1 1 0 0 0 0-1.72L9.5 4.34A1 1 0 0 0 8 5.2z" fill="currentColor"/></svg>',
    pause: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="6" y="4.5" width="4.2" height="15" rx="1.2" fill="currentColor"/><rect x="13.8" y="4.5" width="4.2" height="15" rx="1.2" fill="currentColor"/></svg>'
  };

  function build(audio) {
    if (audio.__avp) return;
    audio.__avp = true;
    var title = audio.getAttribute('data-avp-title') || 'this song';
    var known = parseLen(audio.getAttribute('data-avp-length'));
    var src = (audio.querySelector('source') || audio).getAttribute('src') || audio.currentSrc || '';

    var ui = el('div', 'avp', { 'data-state': 'idle' });
    var btn = el('button', 'avp-btn', { type: 'button', 'aria-label': 'Play ' + title });
    btn.innerHTML = '<span class="avp-ring" aria-hidden="true"></span><span class="avp-glyph">' + ICON.play + '</span>';
    var body = el('div', 'avp-body');
    var bar = el('div', 'avp-bar', { role: 'slider', tabindex: '0', 'aria-label': 'Position in ' + title, 'aria-valuemin': '0', 'aria-valuemax': String(known || 0), 'aria-valuenow': '0', 'aria-valuetext': '0 seconds' + (known ? ' of ' + spoken(known) : '') });
    var track = el('div', 'avp-track');
    var buf = el('div', 'avp-buf');
    var fill = el('div', 'avp-fill');
    var knob = el('div', 'avp-knob');
    track.appendChild(buf); track.appendChild(fill); bar.appendChild(track); bar.appendChild(knob);
    var times = el('div', 'avp-times', { 'aria-hidden': 'true' });
    var tNow = el('span', 'avp-now'); tNow.textContent = '0:00';
    var tLeft = el('span', 'avp-left'); tLeft.textContent = known ? '−' + fmt(known) : '';
    times.appendChild(tNow); times.appendChild(tLeft);
    var err = el('p', 'avp-err', { role: 'status' }); err.hidden = true;
    body.appendChild(bar); body.appendChild(times); body.appendChild(err);
    ui.appendChild(btn); ui.appendChild(body);

    audio.removeAttribute('controls');
    audio.classList.add('avp-native');
    audio.parentNode.insertBefore(ui, audio.nextSibling);

    var dragging = false, dragT = 0, card = audio.closest('[data-avp-card]');

    function dur() { return isFinite(audio.duration) && audio.duration > 0 ? audio.duration : known; }
    function setState(s) {
      ui.setAttribute('data-state', s);
      if (card) card.setAttribute('data-state', s);
    }
    function paintTime(t) {
      var d = dur(), p = d ? Math.min(1, Math.max(0, t / d)) : 0;
      fill.style.transform = 'scaleX(' + p + ')';
      knob.style.left = (p * 100) + '%';
      tNow.textContent = fmt(t);
      tLeft.textContent = d ? '−' + fmt(Math.max(0, d - t)) : '';
      bar.setAttribute('aria-valuemax', String(Math.round(d)));
      bar.setAttribute('aria-valuenow', String(Math.round(t)));
      bar.setAttribute('aria-valuetext', spoken(t) + (d ? ' of ' + spoken(d) : ''));
    }
    function paintBuf() {
      var d = dur();
      if (!d || !audio.buffered || !audio.buffered.length) return;
      buf.style.transform = 'scaleX(' + Math.min(1, audio.buffered.end(audio.buffered.length - 1) / d) + ')';
    }
    function paintBtn() {
      var on = !audio.paused && !audio.ended;
      btn.querySelector('.avp-glyph').innerHTML = on ? ICON.pause : ICON.play;
      btn.setAttribute('aria-label', (on ? 'Pause ' : 'Play ') + title);
    }
    function play() {
      err.hidden = true;
      if (audio.ended) audio.currentTime = 0;
      if (audio.readyState < 3) setState('loading');
      var p = audio.play();
      if (p && p.catch) p.catch(function (e) { if (e && e.name !== 'AbortError') fail(); else setState('paused'); });
    }
    function fail() {
      setState('error');
      err.hidden = false;
      err.innerHTML = '';
      err.appendChild(document.createTextNode('This song could not play just now. '));
      var a = el('a', '', { href: src, download: '' }); a.textContent = 'Download it';
      err.appendChild(a);
      err.appendChild(document.createTextNode(' or try again.'));
      paintBtn();
    }
    function seekTo(t) {
      var d = dur(); if (!d) return;
      t = Math.min(d - 0.05, Math.max(0, t));
      try { audio.currentTime = t; } catch (e) {}
      paintTime(t);
    }

    btn.addEventListener('click', function () { if (audio.paused || audio.ended) play(); else audio.pause(); });

    audio.addEventListener('play', function () {
      players.forEach(function (o) { if (o !== audio && !o.paused) o.pause(); });
      setState(audio.readyState < 3 ? 'loading' : 'playing'); paintBtn(); session();
    });
    audio.addEventListener('playing', function () { setState('playing'); paintBtn(); });
    audio.addEventListener('waiting', function () { if (!audio.paused) setState('loading'); });
    audio.addEventListener('pause', function () { if (ui.getAttribute('data-state') !== 'error') setState('paused'); paintBtn(); });
    audio.addEventListener('ended', function () { setState('idle'); paintBtn(); paintTime(0); });
    audio.addEventListener('timeupdate', function () { if (!dragging) paintTime(audio.currentTime); });
    audio.addEventListener('loadedmetadata', function () { if (!dragging) paintTime(audio.currentTime); });
    audio.addEventListener('progress', paintBuf);
    audio.addEventListener('error', fail);
    (audio.querySelector('source') || { addEventListener: function () {} }).addEventListener('error', fail);

    /* The bar: drag anywhere on it; the time follows the finger, the song moves on release. */
    function tAt(x) {
      var r = track.getBoundingClientRect();
      return Math.min(1, Math.max(0, (x - r.left) / r.width)) * dur();
    }
    bar.addEventListener('pointerdown', function (e) {
      if (!dur() || (e.button && e.button !== 0)) return;
      dragging = true; ui.classList.add('is-drag');
      try { bar.setPointerCapture(e.pointerId); } catch (x) {}
      dragT = tAt(e.clientX); paintTime(dragT); e.preventDefault();
    });
    bar.addEventListener('pointermove', function (e) { if (!dragging) return; dragT = tAt(e.clientX); paintTime(dragT); });
    function release() { if (!dragging) return; dragging = false; ui.classList.remove('is-drag'); seekTo(dragT); }
    bar.addEventListener('pointerup', release);
    bar.addEventListener('pointercancel', release);
    bar.addEventListener('keydown', function (e) {
      var t = audio.currentTime, d = dur(), k = e.key;
      if (!d) return;
      if (k === 'ArrowRight' || k === 'ArrowUp') t += 5;
      else if (k === 'ArrowLeft' || k === 'ArrowDown') t -= 5;
      else if (k === 'PageUp') t += 30;
      else if (k === 'PageDown') t -= 30;
      else if (k === 'Home') t = 0;
      else if (k === 'End') t = d - 1;
      else if (k === ' ' || k === 'k' || k === 'K') { e.preventDefault(); btn.click(); return; }
      else return;
      e.preventDefault(); seekTo(t);
    });

    /* The phone's lock screen and headphone buttons. */
    function session() {
      var ms = navigator.mediaSession; if (!ms || !window.MediaMetadata) return;
      try {
        var art = audio.getAttribute('data-avp-art');
        ms.metadata = new MediaMetadata({ title: title, artist: 'Afrovanguard', album: 'Afrovanguard', artwork: art ? [{ src: art, sizes: '256x256', type: 'image/png' }] : [] });
        ms.setActionHandler('play', play);
        ms.setActionHandler('pause', function () { audio.pause(); });
        ms.setActionHandler('seekbackward', function () { seekTo(audio.currentTime - 15); });
        ms.setActionHandler('seekforward', function () { seekTo(audio.currentTime + 15); });
        ms.setActionHandler('seekto', function (d) { if (d && d.seekTime != null) seekTo(d.seekTime); });
      } catch (e) {}
    }

    if (reduce) ui.classList.add('is-still');
    paintTime(audio.currentTime || 0);
    if (audio.readyState >= 1) paintTime(audio.currentTime);
    players.push(audio);
  }

  function init() { Array.prototype.forEach.call(document.querySelectorAll('audio[data-avp]'), build); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
