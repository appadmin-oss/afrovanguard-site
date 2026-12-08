/* assets/site/avshield.js — form protection in the browser (lib/FormGuard.php).
   1. Adds av_ms to every POST form: how long the page was open before sending. Bots send in
      milliseconds; the server scores a form filled in under 2.5 s.
   2. When the site has a Cloudflare Turnstile key (shield.php), puts the challenge in each
      protected form. Most people never see it; it adds cf-turnstile-response to the form.
   window.AvShield.fields() gives {av_ms, turnstile} for forms that send JSON. */
(function () {
  'use strict';
  var t0 = Date.now(), tokens = [];
  var SEL = 'form[data-avct-form], form[data-shield], form[data-avh-sub-form]';
  function stamp(form) {
    var i = form.querySelector('input[name="av_ms"]');
    if (!i) { i = document.createElement('input'); i.type = 'hidden'; i.name = 'av_ms'; form.appendChild(i); }
    i.value = String(Date.now() - t0);
  }
  document.addEventListener('submit', function (e) { if (e.target && e.target.method && e.target.method.toLowerCase() === 'post') stamp(e.target); }, true);
  window.AvShield = {
    fields: function () { return { av_ms: Date.now() - t0, turnstile: tokens[0] || '' }; }
  };
  function turnstile(key) {
    var forms = document.querySelectorAll(SEL); if (!forms.length) return;
    window.avShieldReady = function () {
      [].forEach.call(forms, function (f, n) {
        var box = document.createElement('div'); box.className = 'av-shield'; box.style.margin = '8px 0';
        var btn = f.querySelector('[type=submit]'); (btn && btn.parentNode === f ? f.insertBefore(box, btn) : f.appendChild(box));
        window.turnstile.render(box, { sitekey: key, appearance: 'interaction-only', callback: function (tk) { tokens[n] = tk; tokens[0] = tokens[0] || tk; } });
      });
    };
    var s = document.createElement('script');
    s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=avShieldReady&render=explicit'; s.async = true; s.defer = true;
    document.head.appendChild(s);
  }
  if (window.fetch) fetch('/shield.php', { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (c) { if (c && c.turnstile) turnstile(c.turnstile); }).catch(function () {});
})();
