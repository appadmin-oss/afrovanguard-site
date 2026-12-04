<?php
/**
 * Sanctions outside Conduct (lib/Sanctions.php): Quest demotions, suspensions
 * and ladder fines, integrity findings, NGV withdrawal and probation, account
 * suspensions, and members' requests to review a gate or desk fine.
 *
 * The same rules as Cases and Appeals: nobody decides a case about themselves,
 * one they raised, or one they had a part in; nothing is confirmed before the
 * member has answered or their notice has run; an appeal is heard by somebody
 * who did not decide the case. An interim measure (an account suspension, a
 * finding) is already in force and is undone if it is not confirmed.
 */
declare(strict_types=1);
$waiting = Sanctions::queue('proposed');
$appeals = Sanctions::queue('appeals');
$decided = Sanctions::queue('decided', 80);
$me = (int) $u['id'];
$names = static function (array $rows): array {
    $ids = [];
    foreach ($rows as $r) foreach (['heard_by'] as $k) if ((int) ($r[$k] ?? 0) > 0) $ids[(int) $r[$k]] = true;
    if (!$ids) return [];
    $in = implode(',', array_map('intval', array_keys($ids)));
    $out = [];
    foreach (Database::pdo()->query("SELECT id, name FROM lms_users WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int) $r['id']] = (string) $r['name'];
    return $out;
};
$heardBy = $names($decided);
$answerText = static fn(array $c): string => match ((string) $c['answer']) {
    'accepted'  => 'Accepted it.',
    'contested' => 'Contested it: ' . (string) $c['answer_note'],
    default     => 'No answer yet.',
};
?>
      <section class="pview avp-view qd-view" id="view-sanctions" data-view="sanctions" hidden aria-labelledby="qdSanctionsH">
        <div class="avp-view-head qd-head">
          <div><h1 class="avp-h1" id="qdSanctionsH"><?= e($title) ?></h1>
            <p class="qd-sub">Everything that can be done to a member outside a mentor's case comes here. The member is told when it is raised and has until their notice runs (at least <?= Sanctions::noticeDays() ?> day<?= Sanctions::noticeDays() === 1 ? '' : 's' ?>) to answer; it can be rejected at any time but confirmed only after that. They may appeal once, within <?= Sanctions::appealDays() ?> days, to somebody who did not decide it. Anything left undecided <?= Sanctions::DECIDE_DAYS ?> days after its notice goes to the superadmins.</p></div>
        </div>

        <div class="qd-stack">
<?php if (!$waiting && !$appeals): ?>
          <div class="avp-card"><div class="avp-card-body"><p class="qd-empty">Nothing is waiting.</p></div></div>
<?php endif; ?>
<?php foreach ($waiting as $c):
    $no = Sanctions::conflict($c, $me);
    $ready = Sanctions::noticeOver($c); ?>
          <article class="avp-card qd-sug" aria-labelledby="qdSan<?= (int) $c['id'] ?>">
            <div class="avp-card-head">
              <h2 id="qdSan<?= (int) $c['id'] ?>"><?= e((string) ($c['subject_name'] ?? ('Member #' . (int) $c['subject_id']))) ?> <span class="qd-cell-sub"><?= e(Sanctions::label($c)) ?></span></h2>
              <span class="qd-kindtag" data-kind="<?= e((string) $c['kind']) ?>"><?= (int) $c['interim'] === 1 ? 'In force while decided' : 'Proposed' ?></span>
            </div>
            <div class="avp-card-body">
              <dl class="qd-facts">
                <dt>What was seen</dt><dd><?= e((string) $c['evidence']) ?> <span class="qd-cell-sub">Raised by <?= e((string) ($c['proposer_name'] ?? 'the system')) ?>, <?= e(substr((string) $c['created_at'], 0, 10)) ?></span></dd>
                <dt>Their answer</dt><dd><?= e($answerText($c)) ?><?= $ready ? '' : ' <span class="qd-cell-sub">Notice runs until ' . e(substr((string) $c['notice_until'], 0, 10)) . '</span>' ?></dd>
              </dl>
<?php if (!empty($c['payload']['retaliation_check'])): ?>
              <p class="qd-hint">The safeguarding lead has been asked to look at this before it is decided. Ask them before you confirm it.</p>
<?php endif; ?>
<?php if ($no !== ''): ?>
              <p class="qd-hint"><?= e($no) ?></p>
<?php else: ?>
              <form class="qd-inline" method="post" action="/mentorship/conduct.php" data-qd-ajax data-qd-remove="article">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="sanction_decide"><input type="hidden" name="sanction_id" value="<?= (int) $c['id'] ?>">
                <label class="qd-grow"><span class="av-sr">Reason for the decision</span><input type="text" name="note" maxlength="2000" placeholder="Reason (the member reads it; needed to reject)"></label>
                <button class="avp-btn avp-btn--sq" type="submit" name="how" value="reject">Reject</button>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit" name="how" value="confirm"<?= $ready ? '' : ' disabled title="Not before their notice runs or they answer"' ?>>Confirm</button>
              </form>
<?php endif; ?>
            </div>
          </article>
<?php endforeach; ?>

<?php foreach ($appeals as $c):
    $no = Sanctions::conflict($c, $me, true);
    $money = in_array((string) $c['kind'], Sanctions::MONEY, true); ?>
          <article class="avp-card qd-sug" aria-labelledby="qdSanA<?= (int) $c['id'] ?>">
            <div class="avp-card-head">
              <h2 id="qdSanA<?= (int) $c['id'] ?>"><?= e((string) ($c['subject_name'] ?? ('Member #' . (int) $c['subject_id']))) ?> <span class="qd-cell-sub"><?= e(Sanctions::label($c)) ?></span></h2>
              <span class="qd-kindtag" data-kind="appeal"><?= $c['kind'] === 'fine_review' ? 'Fine review' : 'Appeal' ?></span>
            </div>
            <div class="avp-card-body">
              <dl class="qd-facts">
                <dt><?= $c['kind'] === 'fine_review' ? 'The fine' : 'What was seen' ?></dt><dd><?= e((string) $c['evidence']) ?></dd>
<?php if ($c['kind'] !== 'fine_review'): ?>
                <dt>Their answer then</dt><dd><?= e($answerText($c)) ?></dd>
                <dt>Confirmed</dt><dd><?= e((string) ($c['decider_name'] ?? '')) ?>, <?= e(substr((string) $c['decided_at'], 0, 10)) ?><?= trim((string) $c['decision_note']) !== '' ? ' — ' . e((string) $c['decision_note']) : '' ?></dd>
<?php endif; ?>
                <dt>Grounds</dt><dd><?= e((string) $c['appeal_grounds']) ?> <span class="qd-cell-sub">lodged <?= e(substr((string) $c['appealed_at'], 0, 10)) ?></span></dd>
              </dl>
<?php if ($no !== ''): ?>
              <p class="qd-hint"><?= e($no) ?></p>
<?php else: ?>
              <form class="qd-inline qd-appeal" method="post" action="/mentorship/conduct.php" data-qd-ajax data-qd-remove="article">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="sanction_hear"><input type="hidden" name="sanction_id" value="<?= (int) $c['id'] ?>">
                <label class="qd-grow"><span class="av-sr">Reason for the decision</span><input type="text" name="note" maxlength="2000" required placeholder="Reason — the member reads it"></label>
<?php if ($money): ?>
                <label class="qd-appeal-to"><span class="av-sr">Reduce to</span><input type="text" name="new_value" inputmode="numeric" placeholder="Reduce to ₦"></label>
<?php endif; ?>
                <button class="avp-btn avp-btn--sq" type="submit" name="outcome" value="upheld">Uphold</button>
<?php if ($money): ?>
                <button class="avp-btn avp-btn--sq" type="submit" name="outcome" value="reduced">Reduce</button>
<?php endif; ?>
                <button class="avp-btn avp-btn--ink avp-btn--sq" type="submit" name="outcome" value="overturned">Overturn</button>
              </form>
<?php endif; ?>
            </div>
          </article>
<?php endforeach; ?>
        </div>

<?php if ($decided): ?>
        <section class="avp-card qd-gap" aria-labelledby="qdSanDoneH">
          <div class="avp-card-head"><h2 id="qdSanDoneH">Decided</h2></div>
          <div class="qd-table-wrap">
            <table class="qd-table qd-table--quiet">
              <caption class="av-sr">Sanctions already decided</caption>
              <thead><tr><th scope="col">Member</th><th scope="col">What</th><th scope="col">Outcome</th><th scope="col">Decided by</th><th scope="col" class="qd-c-num">On</th></tr></thead>
              <tbody>
<?php foreach ($decided as $c): ?>
                <tr><td><?= e((string) ($c['subject_name'] ?? '')) ?></td><td><?= e(Sanctions::label($c)) ?></td>
                  <td><?= e(Sanctions::STATUSES[(string) $c['status']] ?? (string) $c['status']) ?><?php if ((string) $c['appeal_status'] !== '' && $c['appeal_status'] !== 'open'): ?> · appeal <?= e(strtolower(Sanctions::APPEAL_OUTCOMES[(string) $c['appeal_status']] ?? (string) $c['appeal_status'])) ?><?= (int) $c['heard_by'] > 0 ? ' by ' . e($heardBy[(int) $c['heard_by']] ?? '') : '' ?><?php endif; ?><?php if (trim((string) $c['decision_note']) !== ''): ?><span class="qd-cell-sub"><?= e((string) $c['decision_note']) ?></span><?php endif; ?></td>
                  <td><?= e((string) ($c['decider_name'] ?? '')) ?></td><td class="qd-c-num av-num"><?= e(substr((string) $c['decided_at'], 0, 10)) ?></td></tr>
<?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
<?php endif; ?>
      </section>
