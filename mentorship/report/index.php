<?php
/**
 * mentorship/report/index.php — one Influence Report, written together (COI Phase 5, ADR 0017).
 *
 *   /mentorship/report/?id=N   the member, their Circle Lead, and (for a note only) their partners
 *
 * Each person edits their own part in place; it saves as they type. Member and
 * Lead talk in the conversation beside it. SSR + a small inline JS that drives
 * /mentorship/api.php.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/Mentorship.php';
require_once AV_ROOT . '/lib/Circles.php';

$u = LmsAuth::user();
$id = (int) ($_GET['id'] ?? 0);
$R = $u ? InfluenceReports::view($id, (int) $u['id']) : null;
if ($u && !$R) http_response_code(404);

render_head([
    'title'     => 'Influence Report — Afrovanguard',
    'desc'      => 'An Influence Report, written by a Vanguard, their Circle Lead and their accountability partners.',
    'canonical' => rtrim(SITE_URL, '/') . '/mentorship/report/',
    'robots'    => 'noindex, nofollow',
    'css'       => ['/community/community.css'],
]);
render_nav('mentorship');

$initials = static function (string $n): string {
    $p = preg_split('/\s+/', trim($n)) ?: [];
    return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr((string) end($p), 0, 1) : ''));
};
$hue = static fn (string $n): int => (int) (hexdec(substr(md5($n), 0, 6)) % 360);
$av = static fn (string $n, string $cls = '') => '<span class="ir-av ' . $cls . '" style="--h:' . $hue($n) . '" aria-hidden="true">' . e($initials($n)) . '</span>';
$when = static fn (string $at): string => $at !== '' ? CircleSessions::local($at, 'j M, g:ia') : '';
$day = static fn (string $d): string => $d !== '' ? date('j M Y', strtotime($d)) : '';

if (!$u):
?>
<main id="main" tabindex="-1" class="cm"><div class="cm-wrap"><div class="cm-card" style="max-width:560px;margin:60px auto;padding:36px">
  <header class="page-head page-head--center" style="padding:0">
    <p class="page-eyebrow">Circles of Influence</p><h1 class="page-title">Influence Report</h1>
    <p class="page-lead">Sign in to open this report.</p>
    <div class="page-actions"><a class="cm-post-btn" data-login-link href="/login?next=<?= e(rawurlencode('/mentorship/report/?id=' . $id)) ?>">Sign in</a></div>
  </header>
</div></div></main>
<?php render_footer(); exit; endif;

if (!$R):
?>
<main id="main" tabindex="-1" class="cm ir"><div class="cm-wrap ir-wrap">
  <p class="ir-back"><a href="/mentorship/">← Mentorship</a></p>
  <div class="cm-card ir-card"><h1 class="ir-h2">Report not found</h1><p class="ir-muted">It may belong to someone else, or the link is old. Your reports are listed on the Mentorship page.</p></div>
</div></main>
<?php render_footer(); exit; endif;

$role = $R['role'];
$first = static fn (string $n): string => (string) (preg_split('/\s+/', trim($n))[0] ?? $n);
$mFirst = $first($R['member']); $lFirst = $first($R['lead']);

/* ── A partner: one note, nothing else ── */
if ($role === 'partner'):
?>
<main id="main" tabindex="-1" class="cm ir"><div class="cm-wrap ir-wrap ir-wrap--narrow">
  <p class="ir-back"><a href="/mentorship/">← Mentorship</a></p>
  <section class="cm-card ir-card ir-partner">
    <p class="ir-eyebrow">Influence Report · <?= e($R['session']) ?></p>
    <h1 class="ir-h1"><?= $av($R['member'], 'ir-av--lg') ?> What did you see <?= e($mFirst) ?> do?</h1>
    <p class="ir-muted">You are <?= e($mFirst) ?>'s accountability partner. A sentence or two about what you saw them do this session goes into their report, under your name. You will not see the rest of the report.</p>
<?php if ($R['can_note']): ?>
    <form class="ir-form" data-ir-witness>
      <textarea name="body" rows="5" maxlength="<?= InfluenceReports::MAX_NOTE ?>" placeholder="I saw <?= e($mFirst) ?>…"><?= e($R['my_note']) ?></textarea>
      <div class="ir-row"><button class="ir-btn ir-btn--gold" type="submit"><?= $R['my_note'] !== '' ? 'Update my note' : 'Add my note' ?></button><span class="ir-status" aria-live="polite"></span></div>
    </form>
<?php else: ?>
    <blockquote class="ir-quote"><?= nl2br(e($R['my_note'] ?: 'You did not add a note.')) ?></blockquote>
    <p class="ir-muted">The report is final.</p>
<?php endif; ?>
  </section>
</div></main>
<?php else:

/* ── Member or Lead: the whole report ── */
$F = $R['facts']; $P = $R['progress']; $C = $R['can'];
$steps = ['draft' => 'Writing together', 'review' => 'Review', 'final' => 'Final'];
$order = array_keys($steps); $at = array_search($R['status'], $order, true);
$daysLeft = $R['status'] === 'review' && $R['review_ends_at'] !== '' ? max(0, (int) ceil((strtotime($R['review_ends_at'] . ' UTC') - time()) / 86400)) : null;
$sess = $F['sessions'] ?? ['attended' => 0, 'missed' => 0, 'unmarked' => 0];
$cm = $F['commitments'] ?? ['done' => 0, 'missed' => 0, 'open' => 0];
$held = (int) $sess['attended'] + (int) $sess['missed'] + (int) $sess['unmarked'];
$closed = (int) $cm['done'] + (int) $cm['missed'];
$me = $role === 'member' ? 'member' : 'lead';
?>
<main id="main" tabindex="-1" class="cm ir" data-ir="<?= (int) $R['id'] ?>" data-role="<?= e($role) ?>"><div class="cm-wrap ir-wrap">
  <p class="ir-back"><a href="/mentorship/">← Mentorship</a></p>

  <header class="ir-hero">
    <div class="ir-hero-main">
      <p class="ir-eyebrow">Influence Report · <?= e($R['session']) ?> · <?= e($day($R['from'])) ?> – <?= e($day($R['to'])) ?></p>
      <h1 class="ir-h1"><?= $av($R['member'], 'ir-av--lg') ?><span><?= e($R['member']) ?></span></h1>
      <ol class="ir-steps" aria-label="Where this report is">
<?php foreach ($steps as $k => $label): $i = array_search($k, $order, true); ?>
        <li class="<?= $i < $at ? 'is-done' : ($i === $at ? 'is-now' : '') ?>"<?= $i === $at ? ' aria-current="step"' : '' ?>><span class="ir-dot"></span><?= e($label) ?></li>
<?php endforeach; ?>
      </ol>
<?php if ($R['status'] === 'draft'): ?>
      <p class="ir-hint"><?= $role === 'member' ? 'Write your part below while ' . e($lFirst) . ' writes theirs. It saves as you type. ' . e($lFirst) . ' sends it to you for review when both parts are ready.' : 'Write your part below while ' . e($mFirst) . ' writes theirs. It saves as you type. When you are both ready, send it for review: the facts are then frozen and ' . e($mFirst) . ' has ' . InfluenceReports::REVIEW_DAYS . ' days to correct any of them.' ?></p>
<?php elseif ($R['status'] === 'review'): ?>
      <p class="ir-hint"><b><?= (int) $daysLeft ?> day<?= $daysLeft === 1 ? '' : 's' ?> left in review.</b> <?= $role === 'member' ? 'If a fact is wrong, say so in the conversation as a correction. When you are happy with the report, agree to it.' : 'If ' . e($mFirst) . ' asks for a correction, resolve it in the conversation. It becomes final when they agree, or when review ends with no open correction.' ?></p>
<?php else: ?>
      <p class="ir-hint">Final on <?= e($when($R['finalised_at'])) ?><?= $R['finalised_how'] === 'agreed' ? ', agreed by ' . e($mFirst) : ', when the review period ended' ?>.</p>
<?php endif; ?>
    </div>
    <ul class="ir-people" aria-label="Who is writing this report">
      <li class="<?= $P['reflection'] ? 'is-in' : '' ?>"><?= $av($R['member']) ?><span><b><?= e($mFirst) ?></b><?= $P['reflection'] ? 'Reflection written' : 'Reflection to write' ?> · <?= (int) $P['member_values'] ?>/7 values</span></li>
      <li class="<?= $P['assessment'] ? 'is-in' : '' ?>"><?= $av($R['lead']) ?><span><b><?= e($lFirst) ?> <small>(Lead)</small></b><?= $P['assessment'] ? 'Assessment written' : 'Assessment to write' ?> · <?= (int) $P['lead_values'] ?>/7 values</span></li>
      <li class="<?= $P['witness'] > 0 ? 'is-in' : '' ?>"><span class="ir-av ir-av--ghost" aria-hidden="true"><?= (int) $P['witness'] ?></span><span><b>Partners</b><?= (int) $P['witness'] ?> of <?= max((int) $R['partners_expected'], (int) $P['witness']) ?> note<?= max((int) $R['partners_expected'], (int) $P['witness']) === 1 ? '' : 's' ?></span></li>
    </ul>
  </header>

  <div class="ir-cols">
    <div class="ir-main">

      <section class="ir-section" aria-labelledby="ir-facts-h">
        <div class="ir-sec-h"><h2 class="ir-h2" id="ir-facts-h">From the records</h2><span class="ir-muted"><?= $R['status'] === 'draft' ? 'Counted live' : 'Frozen when sent for review' ?></span></div>
        <div class="ir-tiles">
          <div class="ir-tile"><span class="ir-k">Influence Sessions</span><b><?= (int) $sess['attended'] ?><small> of <?= $held ?></small></b><span class="ir-muted">attended<?= $sess['missed'] ? ' · ' . (int) $sess['missed'] . ' missed' : '' ?></span>
            <span class="ir-meter" aria-hidden="true"><i style="width:<?= $held ? round(100 * $sess['attended'] / $held) : 0 ?>%"></i></span></div>
          <div class="ir-tile"><span class="ir-k">Commitments</span><b><?= (int) $cm['done'] ?><small> kept</small></b><span class="ir-muted"><?= (int) $cm['missed'] ?> missed · <?= (int) $cm['open'] ?> open</span>
            <span class="ir-meter" aria-hidden="true"><i style="width:<?= $closed ? round(100 * $cm['done'] / $closed) : 0 ?>%"></i></span></div>
          <div class="ir-tile"><span class="ir-k">Partner check-ins</span><b><?= (int) ($F['checkins']['received'] ?? 0) ?><small> received</small></b><span class="ir-muted"><?= (int) ($F['checkins']['given'] ?? 0) ?> given to partners</span></div>
          <div class="ir-tile"><span class="ir-k">Journal</span><b><?= (int) ($F['journal']['shared_with_lead'] ?? 0) ?><small> shared</small></b><span class="ir-muted"><?= (int) ($F['journal']['stories'] ?? 0) ?> shareable stor<?= (int) ($F['journal']['stories'] ?? 0) === 1 ? 'y' : 'ies' ?> · private entries are never counted</span></div>
        </div>
<?php if (!empty($F['territories'])): ?>
        <div class="ir-terr">
<?php foreach ($F['territories'] as $t): $act = (int) $t['done'] + (int) $t['missed'] + (int) $t['open'] + (int) $t['shared']; ?>
          <span class="ir-terr-i<?= $act ? ' is-on' : '' ?>"><b><?= e($t['label']) ?></b><?= $act ? (int) $t['done'] . ' kept · ' . (int) $t['shared'] . ' shared' : 'Nothing yet' ?></span>
<?php endforeach; ?>
        </div>
<?php endif; ?>
<?php if (!empty($F['training'])): ?>
        <p class="ir-train"><span class="ir-k">Training finished</span> <?php foreach ($F['training'] as $tr): ?><span class="ir-pill"><?= e($tr['title']) ?></span> <?php endforeach; ?></p>
<?php endif; ?>
      </section>

      <section class="ir-section ir-duo" aria-label="Reflection and assessment">
        <article class="ir-voice">
          <header><?= $av($R['member']) ?><div><b><?= e($mFirst) ?>'s reflection</b><span class="ir-muted">How the session went, in their words</span></div></header>
<?php if ($C['edit_member']): ?>
          <textarea class="ir-ta" data-field="reflection" rows="7" maxlength="<?= InfluenceReports::MAX_TEXT ?>" placeholder="What changed for you this session? What are you proud of, and what will you do differently?"><?= e($R['reflection']) ?></textarea>
<?php else: ?>
          <div class="ir-text<?= $R['reflection'] === '' ? ' is-empty' : '' ?>"><?= $R['reflection'] !== '' ? nl2br(e($R['reflection'])) : e($mFirst) . ' has not written this yet.' ?></div>
<?php endif; ?>
        </article>
        <article class="ir-voice">
          <header><?= $av($R['lead']) ?><div><b><?= e($lFirst) ?>'s assessment</b><span class="ir-muted">The Circle Lead's view</span></div></header>
<?php if ($C['edit_lead']): ?>
          <textarea class="ir-ta" data-field="assessment" rows="7" maxlength="<?= InfluenceReports::MAX_TEXT ?>" placeholder="What did <?= e($mFirst) ?> do well, where did they grow, and what should they work on next?"><?= e($R['assessment']) ?></textarea>
          <label class="ir-rec"><span>Recommendation</span><select data-field="recommendation"><option value="">Choose…</option>
<?php foreach (InfluenceReports::RECOMMENDATIONS as $k => $label): ?>            <option value="<?= e($k) ?>"<?= $R['recommendation'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?></select></label>
<?php else: ?>
          <div class="ir-text<?= $R['assessment'] === '' ? ' is-empty' : '' ?>"><?= $R['assessment'] !== '' ? nl2br(e($R['assessment'])) : e($lFirst) . ' has not written this yet.' ?></div>
<?php if ($R['recommendation_label'] !== ''): ?>          <p class="ir-recb ir-recb--<?= e($R['recommendation']) ?>"><?= e($R['recommendation_label']) ?></p>
<?php endif; ?>
<?php endif; ?>
        </article>
      </section>

      <section class="ir-section" aria-labelledby="ir-values-h">
        <div class="ir-sec-h"><h2 class="ir-h2" id="ir-values-h">The seven values</h2><span class="ir-muted">Evidence, not scores</span></div>
        <div class="ir-values">
<?php foreach ($R['values'] as $i => $v): ?>
          <details class="ir-value"<?= $i === 0 || $v['member'] !== '' || $v['lead'] !== '' ? ' open' : '' ?>>
            <summary><span class="ir-vn"><?= $i + 1 ?></span><span class="ir-vt"><b><?= e($v['name']) ?></b><span class="ir-muted"><?= e($v['line']) ?></span></span>
              <span class="ir-vmark" aria-label="<?= ($v['member'] !== '' ? 1 : 0) + ($v['lead'] !== '' ? 1 : 0) ?> of 2 written"><i class="<?= $v['member'] !== '' ? 'on' : '' ?>"></i><i class="<?= $v['lead'] !== '' ? 'on' : '' ?>"></i></span></summary>
            <div class="ir-vbody">
              <div><span class="ir-k">In <?= e($mFirst) ?>'s words</span>
<?php if ($C['edit_member']): ?>                <textarea class="ir-ta ir-ta--sm" data-value="<?= e($v['key']) ?>" rows="3" maxlength="<?= InfluenceReports::MAX_NOTE ?>" placeholder="A time this session you lived this value"><?= e($v['member']) ?></textarea>
<?php else: ?>                <p class="ir-text<?= $v['member'] === '' ? ' is-empty' : '' ?>"><?= $v['member'] !== '' ? nl2br(e($v['member'])) : 'Not written yet.' ?></p>
<?php endif; ?>
              </div>
              <div><span class="ir-k"><?= e($lFirst) ?> saw</span>
<?php if ($C['edit_lead']): ?>                <textarea class="ir-ta ir-ta--sm" data-value="<?= e($v['key']) ?>" rows="3" maxlength="<?= InfluenceReports::MAX_NOTE ?>" placeholder="What you saw <?= e($mFirst) ?> do"><?= e($v['lead']) ?></textarea>
<?php else: ?>                <p class="ir-text<?= $v['lead'] === '' ? ' is-empty' : '' ?>"><?= $v['lead'] !== '' ? nl2br(e($v['lead'])) : 'Not written yet.' ?></p>
<?php endif; ?>
              </div>
            </div>
          </details>
<?php endforeach; ?>
        </div>
      </section>

      <section class="ir-section" aria-labelledby="ir-wit-h">
        <div class="ir-sec-h"><h2 class="ir-h2" id="ir-wit-h">What partners saw</h2><span class="ir-muted">Accountability partners add these</span></div>
<?php if ($R['witness']): ?>
        <div class="ir-quotes">
<?php foreach ($R['witness'] as $w): ?>
          <figure class="ir-quote"><blockquote><?= nl2br(e($w['body'])) ?></blockquote><figcaption><?= $av($w['name']) ?><?= e($w['name']) ?></figcaption></figure>
<?php endforeach; ?>
        </div>
<?php else: ?>
        <p class="ir-muted">No notes yet. <?= e($mFirst) ?>'s partners can add one from the Mentorship page until the report is final.</p>
<?php endif; ?>
      </section>
    </div>

    <aside class="ir-side" aria-labelledby="ir-conv-h">
      <div class="ir-conv">
        <div class="ir-sec-h"><h2 class="ir-h2" id="ir-conv-h">Conversation</h2><?php if ($R['open_corrections']): ?><span class="ir-badge"><?= (int) $R['open_corrections'] ?> open correction<?= $R['open_corrections'] === 1 ? '' : 's' ?></span><?php endif; ?></div>
        <ol class="ir-thread">
<?php if (!$R['thread']): ?>          <li class="ir-empty">Talk about the report here. Only <?= e($mFirst) ?> and <?= e($lFirst) ?> see it.</li>
<?php endif; ?>
<?php foreach ($R['thread'] as $t): $mine = $t['author_id'] === (int) $u['id']; ?>
<?php if ($t['kind'] === 'note'): ?>          <li class="ir-sys"><?= e($t['body']) ?> <time><?= e($when($t['at'])) ?></time></li>
<?php else: ?>
          <li class="ir-msg<?= $mine ? ' is-me' : '' ?><?= $t['kind'] === 'correction' ? ' is-corr' : '' ?>">
            <div class="ir-msg-h"><?= $av($t['author']) ?><b><?= e($mine ? 'You' : $first($t['author'])) ?></b><?= $t['kind'] === 'correction' ? '<span class="ir-tag">Correction</span>' : '' ?><time><?= e($when($t['at'])) ?></time></div>
            <p><?= nl2br(e($t['body'])) ?></p>
<?php if ($t['kind'] === 'correction'): ?>
<?php if ($t['resolved']): ?>            <p class="ir-res"><b>Resolved by <?= e($t['resolved_by']) ?>:</b> <?= e($t['resolution']) ?></p>
<?php elseif ($C['resolve']): ?>            <form class="ir-resolve" data-ir-resolve="<?= (int) $t['id'] ?>"><input type="text" maxlength="1200" placeholder="What did you change, or why is it right?" aria-label="How you resolved this correction"><button class="ir-btn ir-btn--sm" type="submit">Resolve</button></form>
<?php else: ?>            <p class="ir-res ir-res--open">Waiting for <?= e($lFirst) ?> or staff</p>
<?php endif; ?>
<?php endif; ?>
          </li>
<?php endif; ?>
<?php endforeach; ?>
        </ol>
<?php if ($C['comment']): ?>
        <form class="ir-compose" data-ir-comment>
          <textarea name="body" rows="2" maxlength="<?= InfluenceReports::MAX_NOTE ?>" placeholder="Write to <?= e($role === 'member' ? $lFirst : $mFirst) ?>…" aria-label="Message"></textarea>
<?php if ($C['correct']): ?>          <label class="ir-corr"><input type="checkbox" name="correction"> This is a correction to a fact (your Lead and staff are told)</label>
<?php endif; ?>
          <div class="ir-row"><button class="ir-btn" type="submit">Send</button><span class="ir-status" aria-live="polite"></span></div>
        </form>
<?php endif; ?>
      </div>
    </aside>
  </div>

<?php if ($C['edit_member'] || $C['edit_lead'] || $C['send'] || $C['agree']): ?>
  <div class="ir-bar" role="region" aria-label="Report actions">
    <span class="ir-save" aria-live="polite" data-ir-save><?= $C['edit_member'] || $C['edit_lead'] ? 'Changes save as you type' : '' ?></span>
<?php if ($C['send']): ?>    <button class="ir-btn ir-btn--gold" data-ir-send>Send to <?= e($mFirst) ?> for review</button>
<?php endif; ?>
<?php if ($C['agree']): ?>    <button class="ir-btn ir-btn--gold" data-ir-agree>I agree: make it final</button>
<?php elseif ($role === 'member' && $R['status'] === 'review'): ?>    <span class="ir-muted">You can agree once open corrections are resolved.</span>
<?php endif; ?>
  </div>
<?php endif; ?>
</div></main>
<?php endif; ?>

<style>
  .ir { --ir-r: 16px; }
  .ir-wrap { max-width: 1180px; margin: 0 auto; padding: 0 0 96px; }
  .ir-wrap--narrow { max-width: 640px; }
  .ir-back { margin: 18px 0 10px; font-size: 13.5px; } .ir-back a { color: var(--muted); text-decoration: none; } .ir-back a:hover { color: var(--ink); }
  .ir-muted { color: var(--muted); font-size: 13px; }
  .ir-eyebrow { font-size: 12px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 0 0 8px; }
  .ir-h1 { font-family: var(--font-heading); font-size: clamp(28px, 4.5vw, 40px); line-height: 1.1; color: var(--ink); margin: 0 0 16px; display: flex; align-items: center; gap: 14px; }
  .ir-h2 { font-family: var(--font-heading); font-size: 21px; color: var(--ink); margin: 0; }
  .ir-k { display: block; font-size: 11.5px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); margin-bottom: 6px; }
  .ir-av { --h: 40; width: 32px; height: 32px; flex: none; border-radius: 50%; display: inline-grid; place-items: center; font-size: 12px; font-weight: 800; letter-spacing: .02em;
           background: hsl(var(--h) 60% 88%); color: hsl(var(--h) 55% 28%); }
  .ir-av--lg { width: 52px; height: 52px; font-size: 18px; }
  .ir-av--ghost { background: var(--surface-2); color: var(--muted); }
  .ir-hero { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 28px; align-items: start; padding: 28px; border-radius: 22px; margin-bottom: 22px;
             background: linear-gradient(135deg, color-mix(in srgb, var(--gold) 14%, var(--surface, #fff)), var(--surface, #fff) 60%); border: 1px solid var(--divider); }
  .ir-steps { list-style: none; display: flex; gap: 6px; padding: 0; margin: 0 0 14px; flex-wrap: wrap; }
  .ir-steps li { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: var(--muted); padding: 6px 12px 6px 8px; border-radius: 999px; background: var(--surface-2); }
  .ir-dot { width: 10px; height: 10px; border-radius: 50%; border: 2px solid currentColor; }
  .ir-steps .is-done { color: #1a6b38; } .ir-steps .is-done .ir-dot { background: currentColor; }
  .ir-steps .is-now { background: var(--ink); color: var(--bg); } .ir-steps .is-now .ir-dot { border-color: var(--gold); background: var(--gold); }
  .ir-hint { margin: 0; font-size: 14px; color: var(--body); line-height: 1.55; max-width: 62ch; }
  .ir-people { list-style: none; padding: 0; margin: 0; display: grid; gap: 8px; }
  .ir-people li { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border-radius: 14px; background: var(--surface, #fff); border: 1px solid var(--divider); font-size: 12.5px; color: var(--muted); position: relative; }
  .ir-people li > span:last-child { display: flex; flex-direction: column; } .ir-people b { color: var(--ink); font-size: 13.5px; }
  .ir-people li.is-in::after { content: ''; position: absolute; right: 12px; width: 18px; height: 18px; border-radius: 50%; background: #1a8a3f url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='3.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M5 12.5l4.5 4.5L19 7.5'/%3E%3C/svg%3E") center/12px no-repeat; }
  .ir-cols { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 24px; align-items: start; }
  .ir-main { display: flex; flex-direction: column; gap: 22px; min-width: 0; }
  .ir-section, .ir-card { background: var(--surface, #fff); border: 1px solid var(--divider); border-radius: var(--ir-r); padding: 22px; }
  .ir-sec-h { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
  .ir-tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
  .ir-tile { background: var(--surface-2); border-radius: 14px; padding: 14px; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
  .ir-tile b { font-size: 28px; font-weight: 800; color: var(--ink); line-height: 1.1; font-variant-numeric: tabular-nums; }
  .ir-tile small { font-size: 13px; font-weight: 600; color: var(--muted); }
  .ir-meter { display: block; height: 6px; border-radius: 99px; background: color-mix(in srgb, var(--ink) 10%, transparent); margin-top: 10px; overflow: hidden; }
  .ir-meter i { display: block; height: 100%; background: var(--gold); border-radius: inherit; }
  .ir-terr { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
  .ir-terr-i { display: inline-flex; flex-direction: column; padding: 8px 12px; border-radius: 12px; border: 1px dashed var(--divider); font-size: 12px; color: var(--muted); }
  .ir-terr-i b { color: var(--ink); font-size: 13px; } .ir-terr-i.is-on { border-style: solid; background: color-mix(in srgb, var(--gold) 10%, transparent); border-color: color-mix(in srgb, var(--gold) 45%, transparent); }
  .ir-train { margin: 14px 0 0; } .ir-pill { display: inline-block; font-size: 12.5px; padding: 4px 10px; border-radius: 999px; background: #e5f5ea; color: #1a6b38; font-weight: 600; margin: 2px 4px 2px 0; }
  .ir-duo { display: grid; grid-template-columns: 1fr 1fr; gap: 0; padding: 0; overflow: hidden; }
  .ir-voice { padding: 22px; display: flex; flex-direction: column; gap: 12px; }
  .ir-voice + .ir-voice { border-left: 1px solid var(--divider); }
  .ir-voice header { display: flex; gap: 12px; align-items: center; } .ir-voice header div { display: flex; flex-direction: column; } .ir-voice header b { color: var(--ink); font-size: 15px; }
  .ir-text { font-size: 15px; line-height: 1.65; color: var(--ink); margin: 0; overflow-wrap: anywhere; } .ir-text.is-empty { color: var(--muted); font-style: italic; font-size: 14px; }
  .ir-ta { width: 100%; box-sizing: border-box; border: 1px solid var(--divider); border-radius: 12px; padding: 12px 14px; font: inherit; font-size: 15px; line-height: 1.6; background: var(--bg); color: var(--ink); resize: vertical; transition: border-color .15s, box-shadow .15s; }
  .ir-ta:focus { outline: none; border-color: var(--gold); box-shadow: 0 0 0 3px color-mix(in srgb, var(--gold) 22%, transparent); }
  .ir-ta--sm { font-size: 14px; }
  .ir-rec { display: flex; flex-direction: column; gap: 6px; font-size: 12.5px; font-weight: 700; color: var(--muted); }
  .ir-rec select { font: inherit; font-size: 14px; padding: 10px 12px; border: 1px solid var(--divider); border-radius: 12px; background: var(--bg); color: var(--ink); }
  .ir-recb { align-self: flex-start; margin: 0; font-size: 13px; font-weight: 700; padding: 6px 12px; border-radius: 999px; background: var(--surface-2); color: var(--ink); }
  .ir-recb--ready { background: #e5f5ea; color: #1a6b38; } .ir-recb--support { background: #fdf0e1; color: #8a4b0b; }
  .ir-values { display: flex; flex-direction: column; gap: 10px; }
  .ir-value { border: 1px solid var(--divider); border-radius: 14px; background: var(--bg); }
  .ir-value[open] { background: var(--surface, #fff); }
  .ir-value summary { list-style: none; cursor: pointer; display: flex; align-items: center; gap: 14px; padding: 14px 16px; }
  .ir-value summary::-webkit-details-marker { display: none; }
  .ir-vn { width: 28px; height: 28px; border-radius: 9px; background: var(--ink); color: var(--bg); display: grid; place-items: center; font-weight: 800; font-size: 13px; flex: none; }
  .ir-vt { flex: 1; min-width: 0; display: flex; flex-direction: column; } .ir-vt b { color: var(--ink); font-size: 15px; }
  .ir-vmark { display: inline-flex; gap: 4px; } .ir-vmark i { width: 9px; height: 9px; border-radius: 50%; background: var(--divider); } .ir-vmark i.on { background: #1a8a3f; }
  .ir-vbody { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; padding: 0 16px 16px 58px; }
  .ir-quotes { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; }
  .ir-quote { margin: 0; padding: 16px; border-radius: 14px; background: var(--surface-2); display: flex; flex-direction: column; gap: 12px; }
  .ir-quote blockquote { margin: 0; font-size: 15px; line-height: 1.6; color: var(--ink); }
  .ir-quote blockquote::before { content: '“'; font-family: var(--font-heading); font-size: 34px; line-height: 0; vertical-align: -12px; color: var(--gold); margin-right: 4px; }
  .ir-quote figcaption { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 700; color: var(--body); }
  .ir-side { position: sticky; top: 84px; }
  .ir-conv { background: var(--surface, #fff); border: 1px solid var(--divider); border-radius: var(--ir-r); padding: 18px; display: flex; flex-direction: column; max-height: calc(100vh - 110px); }
  .ir-badge { font-size: 12px; font-weight: 800; padding: 3px 10px; border-radius: 999px; background: #fdf0e1; color: #8a4b0b; }
  .ir-thread { list-style: none; padding: 0; margin: 0 -4px 12px; overflow-y: auto; display: flex; flex-direction: column; gap: 10px; flex: 1; min-height: 60px; }
  .ir-empty { color: var(--muted); font-size: 13.5px; text-align: center; padding: 18px 8px; border: 1px dashed var(--divider); border-radius: 12px; margin: 0 4px; }
  .ir-sys { text-align: center; font-size: 12px; color: var(--muted); padding: 2px 8px; } .ir-sys time { opacity: .75; margin-left: 4px; }
  .ir-msg { margin: 0 4px; padding: 10px 12px; border-radius: 14px; background: var(--surface-2); }
  .ir-msg.is-me { background: color-mix(in srgb, var(--gold) 14%, var(--surface, #fff)); }
  .ir-msg.is-corr { border: 1px solid #f0c48f; }
  .ir-msg-h { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--ink); } .ir-msg-h .ir-av { width: 22px; height: 22px; font-size: 9.5px; }
  .ir-msg-h time { margin-left: auto; font-size: 11.5px; color: var(--muted); }
  .ir-msg p { margin: 6px 0 0; font-size: 14px; line-height: 1.5; color: var(--ink); overflow-wrap: anywhere; }
  .ir-tag { font-size: 11px; font-weight: 800; padding: 1px 7px; border-radius: 999px; background: #fdf0e1; color: #8a4b0b; }
  .ir-res { font-size: 13px !important; color: #1a6b38 !important; } .ir-res--open { color: #8a4b0b !important; font-weight: 600; }
  .ir-resolve { display: flex; gap: 6px; margin-top: 8px; } .ir-resolve input { flex: 1; min-width: 0; font: inherit; font-size: 13px; padding: 7px 10px; border: 1px solid var(--divider); border-radius: 10px; background: var(--bg); color: var(--ink); }
  .ir-compose { border-top: 1px solid var(--divider); padding-top: 12px; display: flex; flex-direction: column; gap: 8px; }
  .ir-compose textarea, .ir-form textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 14.5px; padding: 10px 12px; border: 1px solid var(--divider); border-radius: 12px; background: var(--bg); color: var(--ink); resize: vertical; }
  .ir-corr { font-size: 12.5px; color: var(--body); display: flex; gap: 8px; align-items: flex-start; line-height: 1.4; } .ir-corr input { accent-color: #c26a13; margin-top: 2px; }
  .ir-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
  .ir-status, .ir-save { font-size: 12.5px; color: var(--muted); } .ir-status.err, .ir-save.err { color: #c0392b; } .ir-save.ok::before { content: '✓ '; color: #1a8a3f; }
  .ir-btn { font: inherit; font-size: 14px; font-weight: 700; padding: 9px 18px; border-radius: 999px; border: 1px solid var(--divider); background: var(--ink); color: var(--bg); cursor: pointer; transition: transform .1s, opacity .15s; }
  .ir-btn:hover { transform: translateY(-1px); } .ir-btn:disabled { opacity: .55; cursor: default; transform: none; }
  .ir-btn--gold { background: var(--gold); border-color: var(--gold); color: #1a1407; } .ir-btn--sm { font-size: 12.5px; padding: 7px 12px; }
  .ir-bar { position: fixed; left: 50%; bottom: 18px; transform: translateX(-50%); z-index: 40; display: flex; align-items: center; gap: 14px; padding: 10px 10px 10px 20px; border-radius: 999px;
            background: color-mix(in srgb, var(--surface, #fff) 88%, transparent); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px); border: 1px solid var(--divider); box-shadow: 0 12px 36px rgba(17, 24, 39, .16); max-width: calc(100vw - 32px); }
  .ir-partner { padding: 28px; } .ir-partner .ir-h1 { font-size: 28px; } .ir-form { display: flex; flex-direction: column; gap: 10px; margin-top: 14px; }
  @media (max-width: 1080px) { .ir-cols { grid-template-columns: 1fr; } .ir-side { position: static; } .ir-conv { max-height: none; } .ir-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  @media (max-width: 820px) { .ir-hero { grid-template-columns: 1fr; padding: 20px; } .ir-duo { grid-template-columns: 1fr; } .ir-voice + .ir-voice { border-left: 0; border-top: 1px solid var(--divider); } .ir-vbody { grid-template-columns: 1fr; padding-left: 16px; } }
  @media (max-width: 560px) { .ir-section { padding: 16px; } .ir-voice { padding: 16px; } .ir-bar { left: 12px; right: 12px; transform: none; border-radius: 18px; flex-wrap: wrap; justify-content: space-between; } .ir-tile b { font-size: 24px; } }
  @media (prefers-reduced-motion: reduce) { .ir-btn, .ir-ta { transition: none; } .ir-btn:hover { transform: none; } }
</style>
<script>
(function () {
  var main = document.querySelector('[data-ir]'), API = '/mentorship/api.php';
  function post(action, payload) {
    return fetch(API + '?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(payload || {}) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Server error.' }; }); })
      .catch(function () { return { ok: false, error: 'Network error. Your text is still here; try again.' }; });
  }
  function reloadSoon() { setTimeout(function () { location.reload(); }, 350); }

  /* A partner's note */
  var wf = document.querySelector('[data-ir-witness]');
  if (wf) wf.addEventListener('submit', function (e) {
    e.preventDefault(); var st = wf.querySelector('.ir-status'), id = +new URLSearchParams(location.search).get('id');
    st.textContent = 'Saving…'; st.className = 'ir-status';
    post('report_witness', { id: id, body: wf.body.value }).then(function (d) { st.textContent = d.ok ? 'Saved. Thank you.' : (d.error || 'Could not save.'); st.className = 'ir-status' + (d.ok ? '' : ' err'); });
  });
  if (!main) return;
  var id = +main.getAttribute('data-ir'), role = main.getAttribute('data-role');
  var save = document.querySelector('[data-ir-save]'), timer = null, pending = false;

  /* Your part saves as you type. */
  function collect() {
    var p = { id: id, values: {} };
    document.querySelectorAll('[data-field]').forEach(function (el) { p[el.getAttribute('data-field')] = el.value; });
    document.querySelectorAll('textarea[data-value]').forEach(function (el) { p.values[el.getAttribute('data-value')] = el.value; });
    return p;
  }
  function flush() {
    timer = null; pending = false;
    if (save) { save.textContent = 'Saving…'; save.className = 'ir-save'; }
    return post(role === 'lead' ? 'report_lead' : 'report_member', collect()).then(function (d) {
      if (save) { save.textContent = d.ok ? 'Saved' : (d.error || 'Could not save'); save.className = 'ir-save ' + (d.ok ? 'ok' : 'err'); }
      return d;
    });
  }
  function queue() { pending = true; if (save) { save.textContent = 'Editing…'; save.className = 'ir-save'; } clearTimeout(timer); timer = setTimeout(flush, 900); }
  document.addEventListener('input', function (e) { if (e.target.matches('[data-field], textarea[data-value]')) queue(); });
  document.addEventListener('change', function (e) { if (e.target.matches('select[data-field]')) { clearTimeout(timer); flush(); } });
  window.addEventListener('beforeunload', function (e) { if (pending) { e.preventDefault(); e.returnValue = ''; } });
  function saved() { return pending ? (clearTimeout(timer), flush()) : Promise.resolve({ ok: true }); }

  document.addEventListener('submit', function (e) {
    var cf = e.target.closest('[data-ir-comment]');
    if (cf) {
      e.preventDefault();
      var st = cf.querySelector('.ir-status'), btn = cf.querySelector('button'), corr = cf.correction && cf.correction.checked;
      if (!cf.body.value.trim()) return;
      btn.disabled = true; st.textContent = 'Sending…'; st.className = 'ir-status';
      saved().then(function () { return post(corr ? 'report_correct' : 'report_comment', { id: id, body: cf.body.value }); })
        .then(function (d) { btn.disabled = false; if (d.ok) reloadSoon(); else { st.textContent = d.error || 'Could not send.'; st.className = 'ir-status err'; } });
      return;
    }
    var rf = e.target.closest('[data-ir-resolve]');
    if (rf) {
      e.preventDefault();
      var b2 = rf.querySelector('button'); b2.disabled = true;
      post('report_resolve', { thread_id: +rf.getAttribute('data-ir-resolve'), note: rf.querySelector('input').value })
        .then(function (d) { if (d.ok) reloadSoon(); else { b2.disabled = false; alert(d.error || 'Could not resolve.'); } });
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && (e.metaKey || e.ctrlKey) && e.target.closest('[data-ir-comment]')) { e.preventDefault(); e.target.closest('form').requestSubmit(); }
  });
  document.addEventListener('click', function (e) {
    var sb = e.target.closest('[data-ir-send]');
    if (sb) {
      if (!confirm('Send this report for review? The facts are frozen now, and ' + 'the member has <?= InfluenceReports::REVIEW_DAYS ?> days to correct any of them.')) return;
      sb.disabled = true;
      saved().then(function () { return post('report_send', { id: id }); }).then(function (d) { if (d.ok) reloadSoon(); else { sb.disabled = false; alert(d.error || 'Could not send.'); } });
      return;
    }
    var ag = e.target.closest('[data-ir-agree]');
    if (ag) {
      if (!confirm('Agree to this report and make it final? It cannot be changed after that.')) return;
      ag.disabled = true;
      saved().then(function () { return post('report_agree', { id: id }); }).then(function (d) { if (d.ok) reloadSoon(); else { ag.disabled = false; alert(d.error || 'Could not finalise.'); } });
    }
  });
})();
</script>
<?php render_footer();
