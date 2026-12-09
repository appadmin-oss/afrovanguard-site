<?php
/**
 * mentorship/journal/index.php — the Influence Journal (COI Phase 4, ADR 0016).
 *
 *   /mentorship/journal/            the member's own journal and territories
 *   /mentorship/journal/?member=ID  what that member chose to share with you (their Circle Lead now)
 *
 * SSR + a small inline JS that drives /mentorship/api.php and reloads on success.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/Mentorship.php';
require_once AV_ROOT . '/lib/Circles.php';

$u = LmsAuth::user();
$memberId = $u ? (int) ($_GET['member'] ?? 0) : 0;
$leadRows = $memberId > 0 ? InfluenceJournal::forLead((int) $u['id'], $memberId) : null;
if ($memberId > 0 && $leadRows === null) http_response_code(403);
render_head([
    'title'     => 'Influence Journal — Afrovanguard',
    'desc'      => 'Write down where your influence reached this week: private by default, shared only when you choose.',
    'canonical' => rtrim(SITE_URL, '/') . '/mentorship/journal/',
    'robots'    => 'noindex, nofollow',
    'css'       => ['/community/community.css'],
]);
render_nav('mentorship');

if (!$u):
?>
<main id="main" tabindex="-1" class="cm"><div class="cm-wrap"><div class="cm-card" style="max-width:560px;margin:60px auto;padding:36px">
  <header class="page-head page-head--center" style="padding:0">
    <p class="page-eyebrow">Circles of Influence</p>
    <h1 class="page-title">Influence Journal</h1>
    <p class="page-lead">Sign in to write in your journal.</p>
    <div class="page-actions"><a class="cm-post-btn" data-login-link href="/login?next=/mentorship/journal/">Sign in</a></div>
  </header>
</div></div></main>
<?php render_footer(); exit; endif;

$uid = (int) $u['id'];
$T = InfluenceJournal::TERRITORIES;
$fmt = static fn (string $at): string => $at !== '' ? CircleSessions::local($at, 'D j M Y') : '';

/* ── A Lead reading what one member shared with them ── */
if ($memberId > 0):
    $rows = $leadRows;
    $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?'); $st->execute([$memberId]);
    $mName = (string) ($st->fetchColumn() ?: 'This member');
?>
<main id="main" tabindex="-1" class="cm ij"><div class="cm-wrap ij-wrap">
  <p class="ij-back"><a href="/mentorship/">← Mentorship</a></p>
<?php if ($rows === null): ?>
  <div class="cm-card ij-card"><h1 class="ij-h">Not available</h1><p class="ij-sub">You can only read the journal of a member in a circle you lead, and only the entries they chose to share with you.</p></div>
<?php else: ?>
  <div class="cm-card ij-card">
    <h1 class="ij-h"><?= e($mName) ?>'s journal</h1>
    <p class="ij-sub">Only the entries <?= e($mName) ?> chose to share with you. Their private entries are never shown, to you or to staff.</p>
<?php if (!$rows): ?>
    <p class="ij-empty">Nothing shared with you yet.</p>
<?php else: foreach ($rows as $r): ?>
    <article class="ij-entry">
      <p class="ij-meta"><span><?= e($fmt($r['created_at'])) ?></span>
<?php if ($r['territory_label'] !== ''): ?>        <span class="ij-tag"><?= e($r['territory_label']) ?></span>
<?php endif; ?>        <span class="ij-kind ij-kind--<?= e($r['kind']) ?>"><?= e($r['kind'] === 'shareable' ? 'Shareable story' : 'Shared with you') ?></span></p>
<?php if ($r['commitment'] !== ''): ?>      <p class="ij-cm">About: <?= e($r['commitment']) ?></p>
<?php endif; ?>
      <div class="ij-body"><?= nl2br(e($r['body'])) ?></div>
    </article>
<?php endforeach; endif; ?>
  </div>
<?php endif; ?>
</div></main>
<?php
    render_footer();
    exit;
endif;

/* ── The member's own journal ── */
$mine     = InfluenceJournal::territoriesOf($uid);
$filter   = isset($T[(string) ($_GET['t'] ?? '')]) ? (string) $_GET['t'] : '';
$entries  = InfluenceJournal::mine($uid, $filter);
$hasLead  = InfluenceJournal::leadOf($uid) > 0;
$choices  = $mine ?: array_keys($T);
$openCms  = Commitments::forMember($uid, 'open', 50);
$summary  = InfluenceJournal::summary($uid);
?>
<main id="main" tabindex="-1" class="cm ij"><div class="cm-wrap ij-wrap">
  <p class="ij-back"><a href="/mentorship/">← Mentorship</a></p>
  <header class="ij-hero">
    <h1>Influence Journal</h1>
    <p>Write where your influence reached: what you did, who it touched, what you learned. Every entry is private unless you choose to share it.</p>
  </header>

  <section class="cm-card ij-card" aria-labelledby="ij-terr-h">
    <h2 class="ij-h2" id="ij-terr-h">Your territories</h2>
    <p class="ij-sub">Pick the places your influence reaches. You can tag commitments and entries with them. Nothing is scored for a territory you leave out.</p>
    <form class="ij-terr" data-ij-terr>
<?php foreach ($T as $k => $label): ?>
      <label class="ij-chip"><input type="checkbox" name="t" value="<?= e($k) ?>"<?= in_array($k, $mine, true) ? ' checked' : '' ?>><span><?= e($label) ?></span></label>
<?php endforeach; ?>
      <div class="ij-row"><button type="submit" class="cm-post-btn ij-sm">Save territories</button><p class="mn-formmsg"></p></div>
    </form>
<?php if ($summary): ?>
    <ul class="ij-sum">
<?php foreach ($summary as $k => $s): ?>
      <li><b><?= e($s['label']) ?></b> <span><?= (int) $s['done'] ?> kept · <?= (int) $s['open'] ?> open<?= $s['missed'] ? ' · ' . (int) $s['missed'] . ' missed' : '' ?> · <?= (int) $s['entries'] ?> entr<?= $s['entries'] === 1 ? 'y' : 'ies' ?></span></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
  </section>

  <section class="cm-card ij-card" aria-labelledby="ij-new-h">
    <h2 class="ij-h2" id="ij-new-h">New entry</h2>
    <form class="ij-form" data-ij-write>
      <label class="ij-field"><span>What happened?</span>
        <textarea name="body" rows="5" maxlength="<?= InfluenceJournal::MAX_BODY ?>" required placeholder="This week I…"></textarea></label>
      <div class="ij-field-row">
        <label class="ij-field"><span>Territory</span><select name="territory"><option value="">None</option>
<?php foreach ($choices as $k): ?>          <option value="<?= e($k) ?>"><?= e($T[$k]) ?></option>
<?php endforeach; ?></select></label>
        <label class="ij-field"><span>About a commitment (optional)</span><select name="commitment_id"><option value="0">None</option>
<?php foreach ($openCms as $c): ?>          <option value="<?= (int) $c['id'] ?>"><?= e(mb_strimwidth((string) $c['title'], 0, 70, '…')) ?></option>
<?php endforeach; ?></select></label>
      </div>
      <fieldset class="ij-who"><legend>Who can see this?</legend>
        <label><input type="radio" name="kind" value="private" checked><span><b>Only me</b> Nobody else, staff included.</span></label>
        <label<?= $hasLead ? '' : ' class="is-off"' ?>><input type="radio" name="kind" value="lead"<?= $hasLead ? '' : ' disabled' ?>><span><b>Me and my Circle Lead</b> <?= $hasLead ? 'Your Lead can read it while you are in their circle.' : 'Join a circle first.' ?></span></label>
        <label<?= $hasLead ? '' : ' class="is-off"' ?>><input type="radio" name="kind" value="shareable"<?= $hasLead ? '' : ' disabled' ?>><span><b>Shareable story</b> Your Lead can read it, and Afrovanguard may use it as an impact story.</span></label>
      </fieldset>
      <label class="ij-consent" hidden><input type="checkbox" name="consent"> I agree that Afrovanguard may use this story, with my name but never my contact details, to show the movement's impact. I can withdraw this at any time by changing who can see the entry.</label>
      <div class="ij-row"><button type="submit" class="cm-post-btn">Save entry</button><p class="mn-formmsg"></p></div>
    </form>
  </section>

  <section class="cm-card ij-card" aria-labelledby="ij-list-h">
    <h2 class="ij-h2" id="ij-list-h">Your entries</h2>
    <nav class="ij-filter" aria-label="Filter by territory">
      <a href="/mentorship/journal/"<?= $filter === '' ? ' aria-current="page"' : '' ?>>All</a>
<?php foreach ($choices as $k): ?>      <a href="?t=<?= e($k) ?>"<?= $filter === $k ? ' aria-current="page"' : '' ?>><?= e($T[$k]) ?></a>
<?php endforeach; ?>
    </nav>
<?php if (!$entries): ?>
    <p class="ij-empty"><?= $filter !== '' ? 'No entries in ' . e($T[$filter]) . ' yet.' : 'No entries yet. Start with one thing you did this week.' ?></p>
<?php else: foreach ($entries as $r): ?>
    <article class="ij-entry" data-ij-entry="<?= (int) $r['id'] ?>">
      <p class="ij-meta"><span><?= e($fmt($r['created_at'])) ?></span>
<?php if ($r['territory_label'] !== ''): ?>        <span class="ij-tag"><?= e($r['territory_label']) ?></span>
<?php endif; ?>        <span class="ij-kind ij-kind--<?= e($r['kind']) ?>"><?= e($r['kind_label']) ?></span></p>
<?php if ($r['commitment'] !== ''): ?>      <p class="ij-cm">About: <?= e($r['commitment']) ?></p>
<?php endif; ?>
      <div class="ij-body"><?= nl2br(e($r['body'])) ?></div>
      <div class="ij-ops">
        <label class="ij-vis"><span class="sr-only">Who can see this</span><select data-ij-kind="<?= (int) $r['id'] ?>" data-was="<?= e($r['kind']) ?>">
<?php foreach (InfluenceJournal::KIND_LABELS as $kk => $kl): ?>          <option value="<?= e($kk) ?>"<?= $kk === $r['kind'] ? ' selected' : '' ?><?= $kk !== 'private' && $kk !== $r['kind'] && !$hasLead ? ' disabled' : '' ?>><?= e($kl) ?></option>
<?php endforeach; ?>        </select></label>
        <button class="mn-chip" data-ij-edit="<?= (int) $r['id'] ?>">Edit entry</button>
        <button class="mn-chip" data-ij-del="<?= (int) $r['id'] ?>">Delete entry</button>
      </div>
      <form class="ij-editf" data-ij-editf="<?= (int) $r['id'] ?>" hidden>
        <textarea name="body" rows="5" maxlength="<?= InfluenceJournal::MAX_BODY ?>"><?= e($r['body']) ?></textarea>
        <div class="ij-row"><button type="submit" class="cm-post-btn ij-sm">Save changes</button><button type="button" class="mn-chip" data-ij-cancel>Cancel edit</button><p class="mn-formmsg"></p></div>
      </form>
    </article>
<?php endforeach; endif; ?>
  </section>
</div></main>

<style>
  .ij-wrap { max-width: 760px; margin: 0 auto; padding-bottom: 48px; display: flex; flex-direction: column; gap: 18px; }
  .ij-back { margin: 18px 0 0; font-size: 13.5px; } .ij-back a { color: var(--muted); text-decoration: none; } .ij-back a:hover { color: var(--ink); }
  .ij-hero h1 { font-family: var(--font-heading); font-size: clamp(28px, 5vw, 38px); color: var(--ink); margin: 4px 0 6px; }
  .ij-hero p { color: var(--muted); font-size: 15px; margin: 0; max-width: 60ch; line-height: 1.55; }
  .ij-card { padding: 22px; }
  .ij-h, .ij-h2 { font-family: var(--font-heading); color: var(--ink); margin: 0 0 6px; } .ij-h { font-size: 26px; } .ij-h2 { font-size: 20px; }
  .ij-sub { color: var(--muted); font-size: 13.5px; margin: 0 0 14px; line-height: 1.5; }
  .ij-terr { display: flex; flex-wrap: wrap; gap: 8px; }
  .ij-chip input { position: absolute; opacity: 0; pointer-events: none; }
  .ij-chip span { display: inline-block; padding: 7px 14px; border-radius: 999px; border: 1px solid var(--divider); background: var(--surface-2); font-size: 13.5px; font-weight: 600; color: var(--body); cursor: pointer; transition: background .15s, border-color .15s; }
  .ij-chip input:checked + span { background: var(--gold); border-color: var(--gold); color: #1a1407; }
  .ij-chip input:focus-visible + span { outline: 2px solid var(--gold); outline-offset: 2px; }
  .ij-row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; width: 100%; margin-top: 4px; }
  .ij-sm { font-size: 13px; padding: 8px 16px; }
  .ij-sum { list-style: none; padding: 0; margin: 16px 0 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 8px; }
  .ij-sum li { background: var(--surface-2); border-radius: 10px; padding: 9px 12px; font-size: 13px; color: var(--muted); display: flex; flex-direction: column; gap: 2px; }
  .ij-sum b { color: var(--ink); font-size: 14px; }
  .ij-form { display: flex; flex-direction: column; gap: 14px; }
  .ij-field { display: flex; flex-direction: column; gap: 5px; font-size: 13px; font-weight: 600; flex: 1; min-width: 0; }
  .ij-field > span { color: var(--muted); }
  .ij-field textarea, .ij-field select, .ij-editf textarea { border: 1px solid var(--divider); border-radius: 10px; padding: 10px 12px; font: inherit; font-size: 14.5px; background: var(--bg); color: var(--ink); width: 100%; box-sizing: border-box; }
  .ij-field textarea, .ij-editf textarea { resize: vertical; line-height: 1.55; }
  .ij-field-row { display: flex; gap: 14px; flex-wrap: wrap; }
  .ij-who { border: 0; padding: 0; margin: 0; display: grid; gap: 8px; }
  .ij-who legend { font-size: 13px; font-weight: 600; color: var(--muted); margin-bottom: 6px; padding: 0; }
  .ij-who label { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border: 1px solid var(--divider); border-radius: 10px; cursor: pointer; font-size: 13.5px; color: var(--muted); line-height: 1.45; }
  .ij-who label:has(input:checked) { border-color: var(--gold); background: color-mix(in srgb, var(--gold) 10%, transparent); }
  .ij-who label.is-off { opacity: .55; cursor: not-allowed; }
  .ij-who b { display: block; color: var(--ink); font-size: 14px; }
  .ij-who input { margin-top: 3px; accent-color: var(--gold); }
  .ij-consent { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; color: var(--body); line-height: 1.5; background: var(--surface-2); border-radius: 10px; padding: 10px 12px; }
  .ij-consent[hidden] { display: none; }
  .ij-filter { display: flex; flex-wrap: wrap; gap: 6px; margin: 4px 0 12px; }
  .ij-filter a { font-size: 12.5px; font-weight: 600; padding: 5px 12px; border-radius: 999px; background: var(--surface-2); color: var(--body); text-decoration: none; }
  .ij-filter a[aria-current] { background: var(--ink); color: var(--bg); }
  .ij-entry { border-top: 1px solid var(--divider); padding: 14px 0; }
  .ij-entry:first-of-type { border-top: 0; }
  .ij-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 12.5px; color: var(--muted); margin: 0 0 6px; }
  .ij-tag { background: color-mix(in srgb, var(--gold) 18%, transparent); color: var(--ink); border-radius: 999px; padding: 2px 9px; font-weight: 700; }
  .ij-kind { border-radius: 999px; padding: 2px 9px; font-weight: 600; background: var(--surface-2); }
  .ij-kind--lead { background: #e6f0fb; color: #1d4f86; } .ij-kind--shareable { background: #e5f5ea; color: #1a6b38; }
  .ij-cm { font-size: 13px; color: var(--muted); margin: 0 0 6px; font-style: italic; }
  .ij-body { color: var(--ink); font-size: 15px; line-height: 1.6; white-space: normal; overflow-wrap: anywhere; }
  .ij-ops { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 10px; }
  .ij-vis select { font: inherit; font-size: 12.5px; padding: 4px 8px; border: 1px solid var(--divider); border-radius: 999px; background: var(--surface-2); color: var(--body); }
  .ij-wrap .mn-chip { font: inherit; font-size: 12px; font-weight: 700; padding: 5px 12px; border-radius: 999px; border: 1px solid var(--divider); background: var(--surface-2); color: var(--body); cursor: pointer; }
  .ij-wrap .mn-chip:hover { border-color: var(--gold); color: var(--ink); }
  .ij-wrap .mn-chip:disabled { opacity: .6; cursor: default; }
  .ij-wrap .mn-formmsg { font-size: 13px; margin: 0; } .ij-wrap .mn-formmsg.ok { color: #1a8a3f; } .ij-wrap .mn-formmsg.err { color: #c0392b; }
  .ij-editf { margin-top: 10px; display: flex; flex-direction: column; gap: 8px; }
  .ij-editf[hidden] { display: none; }
  .ij-empty { color: var(--muted); font-size: 14px; margin: 6px 0 0; }
  @media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) .ij-kind--lead { background: #1d324a; color: #b9d6f5; } :root:not([data-theme="light"]) .ij-kind--shareable { background: #17382a; color: #a9e3bf; } }
  :root[data-theme="dark"] .ij-kind--lead { background: #1d324a; color: #b9d6f5; } :root[data-theme="dark"] .ij-kind--shareable { background: #17382a; color: #a9e3bf; }
  @media (max-width: 560px) { .ij-card { padding: 16px; } .ij-field-row { flex-direction: column; } }
</style>
<script>
(function () {
  var API = '/mentorship/api.php';
  function post(action, payload) {
    return fetch(API + '?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(payload || {}) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Server error.' }; }); })
      .catch(function () { return { ok: false, error: 'Network error. Check your connection and try again.' }; });
  }
  function say(form, text, ok) { var m = form.querySelector('.mn-formmsg'); if (m) { m.textContent = text; m.className = 'mn-formmsg ' + (ok ? 'ok' : 'err'); } }
  function reloadSoon() { setTimeout(function () { location.reload(); }, 400); }
  var consent = document.querySelector('.ij-consent');
  var CONSENT_TEXT = 'Afrovanguard may use this story, with your name but never your contact details, to show the movement\'s impact. You can withdraw this at any time by changing who can see the entry.\n\nDo you agree?';

  document.addEventListener('change', function (e) {
    if (e.target.name === 'kind' && e.target.closest('[data-ij-write]') && consent) {
      consent.hidden = e.target.value !== 'shareable';
      return;
    }
    var ks = e.target.closest('[data-ij-kind]');
    if (ks) {
      var was = ks.getAttribute('data-was'), to = ks.value, payload = { id: +ks.getAttribute('data-ij-kind'), kind: to };
      if (to === 'shareable') { if (!confirm(CONSENT_TEXT)) { ks.value = was; return; } payload.consent = true; }
      ks.disabled = true;
      post('journal_update', payload).then(function (d) {
        ks.disabled = false;
        if (d.ok) reloadSoon(); else { alert(d.error || 'Could not change who can see this.'); ks.value = was; }
      });
    }
  });

  document.addEventListener('submit', function (e) {
    var tf = e.target.closest('[data-ij-terr]');
    if (tf) {
      e.preventDefault();
      var keys = [].map.call(tf.querySelectorAll('input[name=t]:checked'), function (i) { return i.value; });
      say(tf, 'Saving…', true);
      post('territories_set', { territories: keys }).then(function (d) { if (d.ok) { say(tf, 'Saved.', true); reloadSoon(); } else say(tf, d.error || 'Could not save.', false); });
      return;
    }
    var wf = e.target.closest('[data-ij-write]');
    if (wf) {
      e.preventDefault();
      var kind = (wf.querySelector('input[name=kind]:checked') || {}).value || 'private';
      var btn = wf.querySelector('button[type=submit]'); btn.disabled = true;
      say(wf, 'Saving…', true);
      post('journal_write', { body: wf.body.value, territory: wf.territory.value, commitment_id: +wf.commitment_id.value, kind: kind, consent: !!(wf.consent && wf.consent.checked) })
        .then(function (d) { btn.disabled = false; if (d.ok) { say(wf, 'Saved.', true); reloadSoon(); } else say(wf, d.error || 'Could not save the entry.', false); });
      return;
    }
    var ef = e.target.closest('[data-ij-editf]');
    if (ef) {
      e.preventDefault();
      say(ef, 'Saving…', true);
      post('journal_update', { id: +ef.getAttribute('data-ij-editf'), body: ef.body.value })
        .then(function (d) { if (d.ok) { say(ef, 'Saved.', true); reloadSoon(); } else say(ef, d.error || 'Could not save.', false); });
    }
  });

  document.addEventListener('click', function (e) {
    var ed = e.target.closest('[data-ij-edit]');
    if (ed) { var f = document.querySelector('[data-ij-editf="' + ed.getAttribute('data-ij-edit') + '"]'); if (f) { f.hidden = false; f.body.focus(); } return; }
    var cx = e.target.closest('[data-ij-cancel]');
    if (cx) { cx.closest('form').hidden = true; return; }
    var dl = e.target.closest('[data-ij-del]');
    if (dl) {
      if (!confirm('Delete this entry for good? This cannot be undone.')) return;
      dl.disabled = true;
      post('journal_delete', { id: +dl.getAttribute('data-ij-del') }).then(function (d) { if (d.ok) reloadSoon(); else { dl.disabled = false; alert(d.error || 'Could not delete.'); } });
    }
  });
})();
</script>
<?php render_footer();
