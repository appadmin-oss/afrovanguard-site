<?php
/**
 * Promotions: who the engine rates ready for their next level — on the
 * Pyramid Manual's floors when that rule is on — and the gaps for everybody
 * else close to it. The engine suggests; a committee member recommends with
 * the evidence; a different one assesses and promotes, one level, or declines
 * (Constitution Art. V §3).
 */
declare(strict_types=1);
$queue = class_exists('Promotion') ? Promotion::queue() : [];
$ready = array_values(array_filter($queue, static fn($r) => !empty($r['ready'])));
$near = array_values(array_filter($queue, static fn($r) => empty($r['ready'])));
/* Declined promotions a member has asked to have reviewed (Art. V §4): heard by
   somebody who had no part — not the member, the recommender or the assessor. */
$reviews = class_exists('QuestDesk') ? QuestDesk::reviewsOpen() : [];
/* Circle of Influence nominations (lib/LeadershipPath.php, ADR 0019): the Lead
   nominates, an independent reviewer assesses, then the two-person decision. */
$noms = class_exists('LeadershipPath') ? LeadershipPath::board() : [];
$trainMap = class_exists('LeadershipPath') ? LeadershipPath::trainingMap() : [];
$courseList = [];
try { $courseList = Database::pdo()->query("SELECT id, title FROM courses WHERE status = 'published' ORDER BY title")->fetchAll(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) {}
$lpStage = ['open' => 'Waiting for an independent reviewer', 'reviewed' => 'Reviewer supports it: put it to the committee', 'forwarded' => 'With the committee', 'promoted' => 'Promoted: open their circle'];
?>
      <section class="pview avp-view qd-view" id="view-promotions" data-view="promotions" hidden aria-labelledby="qdPromH">
        <div class="avp-view-head qd-head">
          <div><h1 class="avp-h1" id="qdPromH"><?= e($title) ?></h1>
            <p class="qd-sub"><?= AvRules::bool('levels.quest_pyramid')
              ? 'On the Pyramid Manual\'s floors: the next level\'s Quest points and its direct mentees actually met, plus the level rules leadership has switched on. What no record can show — the value assessment, the behaviour score, three major projects — is for the committee: one member recommends with the evidence, and somebody else assesses it and promotes.'
              : 'On the level rules alone — the Pyramid Manual\'s floors are switched off in Rules.' ?></p></div>
        </div>
<?php if ($noms): ?>
        <h2 class="qd-h2">Circle of Influence nominations <span class="qd-cell-sub av-num"><?= count($noms) ?></span></h2>
        <div class="qd-grid">
<?php foreach ($noms as $nm): $f = $nm['facts']; $mine = in_array((int) $u['id'], [$nm['member_id'], $nm['lead_id'], $nm['reviewer_id']], true); ?>
          <article class="avp-card qd-prom" aria-labelledby="lpNom<?= (int) $nm['id'] ?>">
            <div class="avp-card-head"><h3 id="lpNom<?= (int) $nm['id'] ?>"><?= e($nm['member']) ?></h3>
              <span class="qd-ladder"><span class="qd-lvl"><?= e($nm['from_level']) ?></span><span aria-hidden="true">→</span><span class="qd-lvl qd-lvl--next"><?= e($nm['to_level']) ?></span></span></div>
            <div class="avp-card-body">
              <p class="qd-hint"><b><?= e($lpStage[$nm['status']] ?? $nm['status']) ?></b> · nominated <?= e($nm['created_at']) ?> by <?= e($nm['lead']) ?> (<?= e($nm['circle']) ?>)</p>
              <p class="qd-hint">Lead: <?= e($nm['statement']) ?></p>
              <ul class="qd-checks">
                <li class="<?= $f['reports'] >= $nm['guide']['reports'] ? 'is-ok' : 'is-gap' ?>"><?= (int) $f['reports'] ?> final Influence Report<?= $f['reports'] === 1 ? '' : 's' ?> (guide <?= (int) $nm['guide']['reports'] ?>)</li>
                <li class="<?= ($f['attendance_pct'] ?? 0) >= $nm['guide']['attendance_pct'] ? 'is-ok' : 'is-gap' ?>">Attendance <?= $f['attendance_pct'] === null ? 'not recorded' : (int) $f['attendance_pct'] . '%' ?> (guide <?= (int) $nm['guide']['attendance_pct'] ?>%)</li>
                <li class="<?= ($f['commitments_pct'] ?? 0) >= $nm['guide']['commitments_pct'] ? 'is-ok' : 'is-gap' ?>">Commitments kept <?= $f['commitments_pct'] === null ? 'not recorded' : (int) $f['commitments_pct'] . '%' ?> (guide <?= (int) $nm['guide']['commitments_pct'] ?>%)</li>
<?php foreach ($nm['training'] as $tc): ?>                <li class="<?= $tc['done'] ? 'is-ok' : 'is-gap' ?>">Course: <?= e($tc['title']) ?><?= $tc['done'] ? ' (finished ' . e($tc['on']) . ')' : ' (not finished)' ?></li>
<?php endforeach; ?>
              </ul>
              <p class="qd-hint">The guides are the framework's recommendations, not rules. Numbers alone never promote anyone.</p>
<?php if ($nm['reviewer_id'] > 0 && $nm['status'] !== 'open'): ?>
              <p class="qd-hint">Independent reviewer (<?= e($nm['reviewer']) ?>): <?= e($nm['review_note']) ?></p>
<?php elseif ($nm['reviewer_id'] > 0): ?>
              <p class="qd-hint">With <?= e($nm['reviewer']) ?> for review.</p>
<?php endif; ?>
<?php if ($mine): ?>
              <p class="qd-hint">You had a part in this nomination, so somebody else acts on it.</p>
<?php elseif ($nm['status'] === 'open' && $nm['reviewer_id'] === 0): $cands = LeadershipPath::reviewerCandidates((int) $nm['id']); ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax>
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="lp_assign"><input type="hidden" name="id" value="<?= (int) $nm['id'] ?>">
                <label class="qd-grow"><span class="av-sr">Independent reviewer</span>
                  <select name="reviewer_id" required><option value="">Choose a reviewer outside their circle chain…</option>
<?php foreach ($cands as $cd): ?>                    <option value="<?= (int) $cd['id'] ?>"><?= e($cd['name']) ?> (<?= e($cd['level']) ?>)</option>
<?php endforeach; ?>
                  </select></label>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit">Name reviewer</button>
              </form>
<?php elseif ($nm['status'] === 'reviewed'): ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax data-qd-remove="article">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="lp_forward"><input type="hidden" name="id" value="<?= (int) $nm['id'] ?>">
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit">Recommend for <?= e($nm['to_level']) ?></button>
                <span class="qd-hint">A different committee member then assesses it.</span>
              </form>
<?php elseif ($nm['status'] === 'forwarded'): $rec = QuestDesk::pendingPromotion($nm['member_id']); ?>
<?php if ($rec && (int) $rec['recommended_by'] === (int) $u['id']): ?>
              <p class="qd-hint">You recommended this, so somebody else assesses it.</p>
<?php elseif ($rec): ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax data-qd-remove="article">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="user_id" value="<?= (int) $nm['member_id'] ?>"><input type="hidden" name="to" value="<?= e($nm['to_level']) ?>">
                <label class="qd-grow"><span class="av-sr">Your assessment</span><input type="text" name="assessment" maxlength="4000" required placeholder="Your assessment: what you checked, and what you found"></label>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit" name="op" value="promote">Promote to <?= e($nm['to_level']) ?></button>
                <button class="avp-btn avp-btn--sq" type="submit" name="op" value="promote_decline">Decline</button>
              </form>
<?php endif; ?>
<?php elseif ($nm['status'] === 'promoted'): ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax data-qd-remove="article">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="lp_deploy"><input type="hidden" name="id" value="<?= (int) $nm['id'] ?>">
                <label class="qd-grow"><span class="av-sr">Circle name</span><input type="text" name="name" maxlength="120" required value="<?= e(strtok($nm['member'], ' ')) ?>'s Circle"></label>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit">Open their circle</button>
                <span class="qd-hint">Filled from members waiting for a circle. Their mentor profile must be approved first.</span>
              </form>
<?php endif; ?>
            </div>
          </article>
<?php endforeach; ?>
        </div>
<?php endif; ?>
        <details class="avp-card qd-train"<?= $trainMap ? '' : ' open' ?>>
          <summary class="avp-card-head"><h2 class="qd-h2">Training required for each level</h2></summary>
          <div class="avp-card-body">
            <p class="qd-hint">Academy courses a member must finish before a promotion to that level takes effect. The committee or a superadmin sets them.</p>
<?php foreach (array_slice(Levels::order(), 1) as $lv): ?>
            <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax>
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="lp_training"><input type="hidden" name="level" value="<?= e($lv) ?>">
              <span class="qd-lvl"><?= e($lv) ?></span> <span class="qd-hint"><?= e(Levels::labelOf($lv)) ?>:</span>
              <label class="qd-grow"><span class="av-sr">Courses for <?= e(Levels::labelOf($lv)) ?></span>
                <select name="courses[]" multiple size="<?= max(2, min(5, count($courseList))) ?>">
<?php foreach ($courseList as $co): ?>                  <option value="<?= (int) $co['id'] ?>"<?= in_array((int) $co['id'], $trainMap[$lv] ?? [], true) ? ' selected' : '' ?>><?= e((string) $co['title']) ?></option>
<?php endforeach; ?>
                </select></label>
              <button class="avp-btn avp-btn--sq" type="submit">Save</button>
            </form>
<?php endforeach; ?>
          </div>
        </details>
<?php if ($reviews): ?>
        <h2 class="qd-h2">Reviews asked <span class="qd-cell-sub av-num"><?= count($reviews) ?></span></h2>
        <div class="qd-grid">
<?php foreach ($reviews as $rv): $part = in_array((int) $u['id'], [(int) $rv['member_id'], (int) $rv['recommended_by'], (int) $rv['assessed_by']], true); ?>
          <article class="avp-card qd-prom" aria-labelledby="qdRev<?= (int) $rv['id'] ?>">
            <div class="avp-card-head"><h3 id="qdRev<?= (int) $rv['id'] ?>"><?= e((string) ($rv['name'] ?? '')) ?></h3>
              <span class="qd-ladder"><span class="qd-lvl"><?= e((string) $rv['from_level']) ?></span><span aria-hidden="true">→</span><span class="qd-lvl qd-lvl--next"><?= e((string) $rv['to_level']) ?></span></span></div>
            <div class="avp-card-body">
              <p class="qd-hint">Recommended: <?= e((string) $rv['evidence']) ?></p>
              <p class="qd-hint">Declined: <?= e((string) $rv['assessment']) ?></p>
              <p class="qd-hint">Their grounds: <?= e((string) $rv['review_grounds']) ?></p>
<?php if ($part): ?>
              <p class="qd-hint">You had a part in this, so somebody else hears the review.</p>
<?php else: ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax data-qd-remove="article">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="promotion_hear"><input type="hidden" name="rec_id" value="<?= (int) $rv['id'] ?>">
                <label class="qd-grow"><span class="av-sr">Your finding</span><input type="text" name="note" maxlength="4000" required placeholder="What you checked, and what you found"></label>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit" name="outcome" value="promoted">Promote to <?= e((string) $rv['to_level']) ?></button>
                <button class="avp-btn avp-btn--sq" type="submit" name="outcome" value="upheld">Uphold the decline</button>
              </form>
<?php endif; ?>
            </div>
          </article>
<?php endforeach; ?>
        </div>
<?php endif; ?>
<?php if (!$queue): ?>
        <div class="avp-card"><div class="avp-card-body"><p class="qd-empty">Nobody is close to their next level yet.</p></div></div>
<?php endif; ?>
<?php foreach (['Ready' => $ready, 'Close, not yet' => $near] as $head => $rows): if (!$rows) continue; ?>
        <h2 class="qd-h2"><?= e($head) ?> <span class="qd-cell-sub av-num"><?= count($rows) ?></span></h2>
        <div class="qd-grid">
<?php foreach ($rows as $r): $self = (int) $r['user_id'] === (int) $u['id']; $rev = $r['review'] ?? null; ?>
          <article class="avp-card qd-prom" aria-labelledby="qdProm<?= (int) $r['user_id'] ?>">
            <div class="avp-card-head">
              <h3 id="qdProm<?= (int) $r['user_id'] ?>"><?= e((string) $r['name']) ?></h3>
              <span class="qd-ladder"><span class="qd-lvl"><?= e((string) $r['level']) ?></span><span aria-hidden="true">→</span><span class="qd-lvl qd-lvl--next"><?= e((string) $r['next']) ?></span><span class="av-sr">from <?= e(Levels::labelOf((string) $r['level'])) ?> to <?= e(Levels::labelOf((string) $r['next'])) ?></span></span>
            </div>
            <div class="avp-card-body">
<?php if ($r['reasons']): ?>              <ul class="qd-checks"><?php foreach ($r['reasons'] as $x): ?><li class="is-ok"><?= e((string) $x) ?></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($r['gaps']): ?>              <ul class="qd-checks"><?php foreach ($r['gaps'] as $x): ?><li class="is-gap"><?= e((string) $x) ?></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($rev && $rev['status'] === 'deferred'): ?>
              <p class="qd-hint">Set aside by <?= e((string) $rev['decided_by']) ?>: <?= e((string) ($rev['note'] ?? '')) ?></p>
<?php endif; ?>
<?php $rec = !$self ? QuestDesk::pendingPromotion((int) $r['user_id']) : null; ?>
<?php if ($rec): ?>
              <p class="qd-hint">Recommended for <?= e((string) $rec['to_level']) ?> on <?= e(substr((string) $rec['created_at'], 0, 10)) ?>: <?= e((string) $rec['evidence']) ?></p>
<?php if ((int) $rec['recommended_by'] === (int) $u['id']): ?>
              <p class="qd-hint">You recommended this, so somebody else assesses it.</p>
<?php else: ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax data-qd-remove="article">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="user_id" value="<?= (int) $r['user_id'] ?>">
                <input type="hidden" name="to" value="<?= e((string) $rec['to_level']) ?>">
                <label class="qd-grow"><span class="av-sr">Your assessment</span><input type="text" name="assessment" maxlength="4000" required placeholder="Your assessment — what you checked, and what you found"></label>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit" name="op" value="promote">Promote to <?= e((string) $rec['to_level']) ?></button>
                <button class="avp-btn avp-btn--sq" type="submit" name="op" value="promote_decline">Decline</button>
              </form>
<?php endif; ?>
<?php elseif (!empty($r['ready']) && !$self): ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax>
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="user_id" value="<?= (int) $r['user_id'] ?>">
                <input type="hidden" name="to" value="<?= e((string) $r['next']) ?>">
                <label class="qd-grow"><span class="av-sr">Evidence, or a note to set aside</span><input type="text" name="evidence" maxlength="4000" placeholder="Evidence: value assessment, behaviour score, projects"></label>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit" name="op" value="promote_recommend">Recommend for <?= e((string) $r['next']) ?></button>
                <button class="avp-btn avp-btn--sq" type="submit" name="op" value="defer"<?= $rev ? '' : ' disabled title="Set aside once the engine has written its review"' ?>>Set aside</button>
              </form>
<?php elseif ($self): ?>
              <p class="qd-hint">This is about you, so somebody else decides it.</p>
<?php endif; ?>
            </div>
          </article>
<?php endforeach; ?>
        </div>
<?php endforeach; ?>
      </section>
