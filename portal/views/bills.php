<?php
/**
 * portal/views/bills.php — Bills & appeals: the fines and deductions proposed
 * against this member, put to them like a bill (owner, 2026-10-22).
 *
 *   waiting for your answer   accept it, or contest it with your side
 *   with the committee        answered (or self-reported); a person decides
 *   decided                   approved or not; an approved one may be appealed
 *                             once, in time, and the hearing is shown here
 *   report yourself           a fine or a deduction from the catalogue
 *
 * Every rule — whose case, how late, what is switched on — is Conduct's; this
 * page only draws what Conduct says is possible. Posts go to
 * /mentorship/conduct.php and come back here with ?done= or ?err=.
 */
declare(strict_types=1);

$bId     = (int) $u['id'];
$bRows   = $myBills ?? Conduct::billsFor($bId);   /* the shell reads them once */
$bCsrf   = av_csrf_token();
$bWait   = array_values(array_filter($bRows, static fn($c) => $c['status'] === 'proposed' && (string) $c['response'] === ''));
$bWith   = array_values(array_filter($bRows, static fn($c) => $c['status'] === 'proposed' && (string) $c['response'] !== ''));
$bDone   = array_values(array_filter($bRows, static fn($c) => $c['status'] !== 'proposed'));
$bSelfOn = AvRules::bool('quest.self_report');
$bFineOk = Conduct::fineable($bId);
$bDays   = Conduct::appealDays();
$bPrice  = static fn(array $c): string => $c['kind'] === 'fine' ? '₦' . number_format((int) $c['amount']) : '−' . (int) $c['points'] . ' points';
$bFrom   = static fn(array $c): string => $c['mentor_kind'] === 'self' ? 'You reported this' : 'Proposed by ' . ((string) ($c['mentor_name'] ?? '') !== '' ? $c['mentor_name'] : 'your mentor');
$bDone0  = (string) ($_GET['done'] ?? '');
$bErr    = (string) ($_GET['err'] ?? '');
$bSaid   = ['self_report' => 'Reported. The compliance committee decides it; you will be told.', 'respond' => 'Your answer is with the committee.',
            'appeal' => 'Your appeal is lodged. Somebody who had no part in the decision hears it, and you will be told.', 'self_withdraw' => 'Withdrawn.',
            'sanction_respond' => 'Your answer is with the committee.',
            'sanction_appeal' => 'Your appeal is lodged. Somebody who had no part in the decision hears it, and you will be told.',
            'fine_review' => 'Your request is lodged. Somebody who did not issue the fine reviews it; nothing is taken for it in the meantime.',
            'support_set' => 'Saved. We have emailed them to ask; once they agree, they will get a copy of every notice about you.',
            'support_clear' => 'Removed. They will not get any more copies.',
            'promotion_review' => 'Your request is lodged. Somebody who had no part in the decision reviews it, and you will be told.'][$bDone0] ?? '';
$bSupport = class_exists('SupportPerson') ? SupportPerson::of($bId) : null;

/* Everything else that can be done to a member (lib/Sanctions.php), and the
   gate and desk fines they may ask to have reviewed. */
$bSan = class_exists('Sanctions') ? array_values(array_filter(Sanctions::forMember($bId), static fn($c) => $c['kind'] !== 'fine_review' || $c['appeal_status'] !== '')) : [];
$bReviewable = [];
if (class_exists('Sanctions') && class_exists('NgvLedger') && class_exists('NgvMember') && NgvMember::participant($bId)) {
    $asked = [];
    foreach ($bSan as $c) if ($c['kind'] === 'fine_review') $asked[(int) ($c['payload']['charge_id'] ?? 0)] = true;
    foreach (NgvLedger::charges($bId) as $ch) {
        $adj = (string) $ch['kind'] === 'adjustment' && (string) ($ch['source'] ?? '') === 'staff';
        if (((string) $ch['kind'] !== 'fine' && !$adj) || isset($asked[(int) $ch['id']])) continue;
        if (strtotime((string) $ch['created_at'] . ' UTC') < time() - Sanctions::appealDays() * 86400) continue;
        if (Sanctions::caseFine((int) $ch['id'])) continue; /* appealed in its own case, not here */
        $bReviewable[] = $ch;
    }
}

/* Promotions declined, which the member may ask to have reviewed (Art. V §4). */
$bPromo = class_exists('QuestDesk') ? QuestDesk::declinedFor($bId) : [];

/* What a member may report against themselves: priced catalogue lines only. */
$bPick = [];
if ($bSelfOn) {
    foreach (QuestRules::items('deduction') as $did => $d) {
        if ($d['enabled']) $bPick['deduction'][$did] = '−' . (int) $d['value'] . ' points · ' . $d['label'];
    }
    if ($bFineOk) {
        foreach (QuestRules::items('fine') as $fid => $f) {
            if ($f['enabled'] && $f['value'] !== null) $bPick['fine'][$fid] = '₦' . number_format(QuestMoney::scaleFine($bId, (int) $f['value'])) . ' · ' . $f['label'];
        }
    }
}
?>
      <section class="pview avp-view avp-bills" id="view-bills" data-view="bills" hidden aria-labelledby="avpBillsH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpBillsH">Bills &amp; appeals</h1></div>
        <p class="avp-note avp-quest-intro">A fine or a deduction is put to you the day it is proposed, with what was seen. Accept it, or give your side; the compliance committee reads both and decides. If it is approved and you think it is wrong, you may appeal once, within <?= (int) $bDays ?> days, and somebody new hears it.</p>
<?php if ($bSaid !== ''): ?>
        <p class="avp-bill-flash is-ok" role="status"><?= e($bSaid) ?></p>
<?php elseif ($bErr !== ''): ?>
        <p class="avp-bill-flash is-bad" role="alert"><?= e($bErr) ?></p>
<?php endif; ?>

        <div class="avp-stack">
          <section class="avp-card" aria-labelledby="avpBillsWaitH">
            <div class="avp-card-head"><h2 id="avpBillsWaitH">Waiting for your answer</h2><?php if ($bWait): ?><span class="avp-chip avp-chip--gold"><?= count($bWait) ?></span><?php endif; ?></div>
            <div class="avp-card-body">
<?php if (!$bWait): ?>
              <p class="pc-empty">Nothing is waiting for you.</p>
<?php else: ?>
              <ul class="avp-bills-list">
<?php foreach ($bWait as $c): $left = Conduct::noticeLeft($c); ?>
                <li class="avp-bill">
                  <div class="avp-bill-top"><b><?= e(Conduct::caseLabel($c)) ?></b><span class="avp-bill-price av-num"><?= e($bPrice($c)) ?></span></div>
                  <p class="avp-bill-meta"><?= e($bFrom($c)) ?> · happened <time><?= e((string) $c['occurred_on']) ?></time><?= $left !== '' ? ' · answer by <time>' . e($left) . '</time>' : '' ?></p>
                  <details class="avp-bill-ev"><summary>What was seen</summary><p><?= e((string) $c['evidence']) ?></p></details>
                  <div class="avp-bill-acts">
                    <form method="post" action="/mentorship/conduct.php">
                      <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="respond"><input type="hidden" name="case_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="answer" value="accepted">
                      <button class="avp-btn" type="submit">I accept it</button>
                    </form>
                    <form class="avp-form avp-bill-contest" method="post" action="/mentorship/conduct.php">
                      <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="respond"><input type="hidden" name="case_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="answer" value="contested">
                      <label class="avp-form-wide">Your side <textarea name="note" rows="3" minlength="<?= Conduct::EVIDENCE_MIN ?>" required placeholder="What happened, as you saw it"></textarea></label>
                      <button class="avp-btn avp-btn--ink avp-form-wide" type="submit">Contest it</button>
                    </form>
                  </div>
                </li>
<?php endforeach; ?>
              </ul>
<?php endif; ?>
            </div>
          </section>

<?php if ($bWith): ?>
          <section class="avp-card" aria-labelledby="avpBillsWithH">
            <div class="avp-card-head"><h2 id="avpBillsWithH">With the committee</h2></div>
            <div class="avp-card-body">
              <ul class="avp-bills-list">
<?php foreach ($bWith as $c): ?>
                <li class="avp-bill">
                  <div class="avp-bill-top"><b><?= e(Conduct::caseLabel($c)) ?></b><span class="avp-bill-price av-num"><?= e($bPrice($c)) ?></span></div>
                  <p class="avp-bill-meta"><?= e($bFrom($c)) ?> · <?= e(Conduct::RESPONSES[(string) $c['response']] ?? '') ?> <time><?= e(substr((string) $c['responded_at'], 0, 10)) ?></time></p>
<?php if ($c['mentor_kind'] === 'self'): ?>
                  <form method="post" action="/mentorship/conduct.php">
                    <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="self_withdraw"><input type="hidden" name="case_id" value="<?= (int) $c['id'] ?>">
                    <button class="avp-btn avp-btn--sq" type="submit">Withdraw it</button>
                  </form>
<?php endif; ?>
                </li>
<?php endforeach; ?>
              </ul>
            </div>
          </section>
<?php endif; ?>

          <section class="avp-card" aria-labelledby="avpBillsDoneH">
            <div class="avp-card-head"><h2 id="avpBillsDoneH">Decided</h2></div>
            <div class="avp-card-body">
<?php if (!$bDone): ?>
              <p class="pc-empty">Nothing decided yet.</p>
<?php else: ?>
              <ul class="avp-bills-list">
<?php foreach ($bDone as $c): $until = $c['appeal_id'] ? '' : Conduct::appealOpenUntil($c); ?>
                <li class="avp-bill">
                  <div class="avp-bill-top"><b><?= e(Conduct::caseLabel($c)) ?></b><span class="avp-bill-price av-num"><?= e($bPrice($c)) ?></span></div>
                  <p class="avp-bill-meta"><?= e($bFrom($c)) ?> ·
                    <span class="avp-chip avp-chip--sm avp-chip--<?= $c['status'] === 'approved' ? 'red' : 'green' ?>"><?= $c['status'] === 'approved' ? 'Approved' : 'Not approved' ?></span>
                    <time><?= e(substr((string) $c['decided_at'], 0, 10)) ?></time></p>
<?php if (trim((string) $c['decision_note']) !== ''): ?>
                  <p class="avp-bill-note"><?= e((string) $c['decision_note']) ?></p>
<?php endif; ?>
<?php if ($c['appeal_id']): ?>
                  <p class="avp-bill-meta">Appeal: <span class="avp-chip avp-chip--sm avp-chip--<?= ['open' => 'gold', 'upheld' => 'red', 'overturned' => 'green', 'reduced' => 'indigo'][$c['appeal_status']] ?? 'gold' ?>"><?= e($c['appeal_status'] === 'open' ? 'Being heard' : (Conduct::APPEAL_OUTCOMES[$c['appeal_status']] ?? '')) ?></span>
                    <?= $c['appeal_status'] === 'reduced' ? ' to ' . e($c['kind'] === 'fine' ? '₦' . number_format((int) $c['appeal_value']) : (int) $c['appeal_value'] . ' points') : '' ?></p>
<?php if (trim((string) $c['appeal_note']) !== ''): ?>
                  <p class="avp-bill-note"><?= e((string) $c['appeal_note']) ?></p>
<?php endif; ?>
<?php elseif ($until !== ''): ?>
                  <details class="avp-bill-ev">
                    <summary>Appeal — until <?= e($until) ?></summary>
                    <form class="avp-form" method="post" action="/mentorship/conduct.php">
                      <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="appeal"><input type="hidden" name="case_id" value="<?= (int) $c['id'] ?>">
                      <label class="avp-form-wide">Your grounds <textarea name="grounds" rows="3" minlength="<?= Conduct::EVIDENCE_MIN ?>" required placeholder="Why the decision is wrong, or the price too high"></textarea></label>
                      <button class="avp-btn avp-btn--ink avp-form-wide" type="submit">Lodge the appeal</button>
                    </form>
                  </details>
<?php endif; ?>
                </li>
<?php endforeach; ?>
              </ul>
<?php endif; ?>
            </div>
          </section>

<?php if ($bSan || $bReviewable || $bPromo): ?>
          <section class="avp-card" aria-labelledby="avpSanH">
            <div class="avp-card-head"><h2 id="avpSanH">Other decisions about you</h2></div>
            <div class="avp-card-body">
              <p class="avp-note">A level change, a suspension, a finding, probation, a withdrawal or a fine is put to you before it is confirmed (an account suspension or a finding takes effect at once and is undone if it is not). Answer it, and appeal once if it is confirmed and you think it is wrong. A fine from the gate or the desk can be reviewed by somebody who did not issue it; nothing is taken for it while the review is open.</p>
              <ul class="avp-bills-list">
<?php foreach ($bSan as $c): $until = Sanctions::appealOpenUntil($c); ?>
                <li class="avp-bill">
                  <div class="avp-bill-top"><b><?= e(Sanctions::label($c)) ?></b><span class="avp-chip avp-chip--sm avp-chip--<?= ['proposed' => 'gold', 'confirmed' => 'red', 'rejected' => 'green', 'withdrawn' => 'green'][$c['status']] ?? 'gold' ?>"><?= e($c['kind'] === 'fine_review' ? 'Review asked' : (Sanctions::STATUSES[$c['status']] ?? $c['status'])) ?></span></div>
                  <p class="avp-bill-note"><?= e((string) $c['evidence']) ?></p>
<?php if (trim((string) $c['decision_note']) !== '' && $c['kind'] !== 'fine_review'): ?>
                  <p class="avp-bill-note">Decision: <?= e((string) $c['decision_note']) ?></p>
<?php endif; ?>
<?php if ($c['status'] === 'proposed' && (string) $c['answer'] === ''): ?>
                  <p class="avp-bill-meta">Answer by <time><?= e(substr((string) $c['notice_until'], 0, 10)) ?></time></p>
                  <form class="avp-form" method="post" action="/mentorship/conduct.php">
                    <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="sanction_respond"><input type="hidden" name="sanction_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="answer" value="accepted">
                    <button class="avp-btn" type="submit">Accept it</button>
                  </form>
                  <details class="avp-bill-ev">
                    <summary>Give your side</summary>
                    <form class="avp-form" method="post" action="/mentorship/conduct.php">
                      <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="sanction_respond"><input type="hidden" name="sanction_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="answer" value="contested">
                      <label class="avp-form-wide">Your side <textarea name="note" rows="3" minlength="10" required placeholder="What happened, as you saw it"></textarea></label>
                      <button class="avp-btn avp-btn--ink avp-form-wide" type="submit">Send my side</button>
                    </form>
                  </details>
<?php elseif ($c['status'] === 'proposed'): ?>
                  <p class="avp-bill-meta">You answered: <?= e($c['answer'] === 'accepted' ? 'accepted' : 'contested') ?>. The committee decides.</p>
<?php endif; ?>
<?php if ((string) $c['appeal_status'] !== ''): ?>
                  <p class="avp-bill-meta"><?= $c['kind'] === 'fine_review' ? 'Review' : 'Appeal' ?>: <span class="avp-chip avp-chip--sm avp-chip--<?= ['open' => 'gold', 'upheld' => 'red', 'overturned' => 'green', 'reduced' => 'indigo'][$c['appeal_status']] ?? 'gold' ?>"><?= e($c['appeal_status'] === 'open' ? 'Being heard' : (Sanctions::APPEAL_OUTCOMES[$c['appeal_status']] ?? '')) ?></span></p>
<?php if (trim((string) $c['hearing_note']) !== ''): ?>
                  <p class="avp-bill-note"><?= e((string) $c['hearing_note']) ?></p>
<?php endif; ?>
<?php elseif ($until !== ''): ?>
                  <details class="avp-bill-ev">
                    <summary>Appeal — until <?= e($until) ?></summary>
                    <form class="avp-form" method="post" action="/mentorship/conduct.php">
                      <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="sanction_appeal"><input type="hidden" name="sanction_id" value="<?= (int) $c['id'] ?>">
                      <label class="avp-form-wide">Your grounds <textarea name="grounds" rows="3" minlength="<?= Sanctions::GROUNDS_MIN ?>" required placeholder="Why the decision is wrong"></textarea></label>
                      <button class="avp-btn avp-btn--ink avp-form-wide" type="submit">Lodge the appeal</button>
                    </form>
                  </details>
<?php endif; ?>
                </li>
<?php endforeach; ?>
<?php foreach ($bPromo as $pr): $prUntil = QuestDesk::reviewOpenUntil($pr); $prRev = (string) ($pr['review_status'] ?? ''); ?>
                <li class="avp-bill">
                  <div class="avp-bill-top"><b>Promotion to <?= e(Levels::labelOf((string) $pr['to_level'])) ?></b><span class="avp-chip avp-chip--sm avp-chip--<?= $prRev === 'promoted' ? 'green' : ($prRev === 'open' ? 'gold' : 'red') ?>"><?= e(['open' => 'Review being heard', 'promoted' => 'Promoted on review', 'upheld' => 'Declined — upheld on review'][$prRev] ?? 'Declined') ?></span></div>
                  <p class="avp-bill-note">The committee’s assessment: <?= e((string) $pr['assessment']) ?></p>
<?php if (trim((string) ($pr['review_note'] ?? '')) !== ''): ?>
                  <p class="avp-bill-note">Review: <?= e((string) $pr['review_note']) ?></p>
<?php endif; ?>
<?php if ($prUntil !== ''): ?>
                  <details class="avp-bill-ev">
                    <summary>Ask for a review — until <?= e($prUntil) ?></summary>
                    <form class="avp-form" method="post" action="/mentorship/conduct.php">
                      <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="promotion_review"><input type="hidden" name="rec_id" value="<?= (int) $pr['id'] ?>">
                      <label class="avp-form-wide">Your grounds <textarea name="grounds" rows="3" minlength="<?= Sanctions::GROUNDS_MIN ?>" required placeholder="Why the decision is wrong"></textarea></label>
                      <button class="avp-btn avp-btn--ink avp-form-wide" type="submit">Ask for a review</button>
                    </form>
                  </details>
<?php endif; ?>
                </li>
<?php endforeach; ?>
<?php foreach ($bReviewable as $ch): ?>
                <li class="avp-bill">
                  <div class="avp-bill-top"><b><?= e((string) $ch['kind'] === 'adjustment' ? 'Adjustment' : (NgvLedger::FINE_REASONS[(string) $ch['reason']] ?? 'Fine')) ?></b><span class="avp-bill-price av-num">₦<?= number_format((int) $ch['amount']) ?></span></div>
                  <p class="avp-bill-meta"><?= e((string) $ch['note']) ?></p>
                  <details class="avp-bill-ev">
                    <summary>Ask for a review</summary>
                    <form class="avp-form" method="post" action="/mentorship/conduct.php">
                      <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="fine_review"><input type="hidden" name="charge_id" value="<?= (int) $ch['id'] ?>">
                      <label class="avp-form-wide">Why it is wrong <textarea name="grounds" rows="3" minlength="<?= Sanctions::GROUNDS_MIN ?>" required placeholder="What happened that day, as you saw it"></textarea></label>
                      <button class="avp-btn avp-btn--ink avp-form-wide" type="submit">Ask for a review</button>
                    </form>
                  </details>
                </li>
<?php endforeach; ?>
              </ul>
            </div>
          </section>
<?php endif; ?>

          <section class="avp-card" aria-labelledby="avpBillsSupportH">
            <div class="avp-card-head"><h2 id="avpBillsSupportH">Someone to stand with you</h2></div>
            <div class="avp-card-body">
              <p class="avp-note">You can name one person — a friend, a mentor, somebody at home — to get a copy of every notice about your fines, damage records, conduct cases and sanctions, so they can help you read it and answer it. They cannot answer for you. Only you can add or remove them. They are asked first, and nothing is copied until they agree; they are told if you remove them. A copy says what the notice is about, not the details.</p>
<?php if ($bSupport): ?>
<?php if ($bSupport['confirmed']): ?>
              <p><b><?= e($bSupport['name']) ?></b> (<?= e($bSupport['email']) ?>) gets a copy of your notices.</p>
<?php else: ?>
              <p><b><?= e($bSupport['name']) ?></b> (<?= e($bSupport['email']) ?>) has been asked. Nothing is copied to them until they agree, from the email we sent them.</p>
<?php endif; ?>
              <form class="avp-form" method="post" action="/mentorship/conduct.php">
                <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="support_clear">
                <button class="avp-btn" type="submit"><?= $bSupport['confirmed'] ? 'Stop copying them' : 'Withdraw the request' ?></button>
              </form>
<?php endif; ?>
              <form class="avp-form" method="post" action="/mentorship/conduct.php">
                <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="support_set">
                <label>Their name <input type="text" name="support_name" maxlength="120" required autocomplete="off"></label>
                <label>Their email <input type="email" name="support_email" maxlength="191" required autocomplete="off"></label>
                <button class="avp-btn avp-btn--ink avp-form-wide" type="submit"><?= $bSupport ? 'Name somebody else instead' : 'Name them' ?></button>
              </form>
            </div>
          </section>

<?php if ($bSelfOn && $bPick): ?>
          <section class="avp-card" aria-labelledby="avpBillsSelfH">
            <div class="avp-card-head"><h2 id="avpBillsSelfH">Report yourself</h2></div>
            <div class="avp-card-body">
              <p class="avp-note">Owning a lapse before anybody else raises it is part of accountability. It is decided like any other case, by somebody else, and it cannot be appealed — you said it happened.</p>
              <form class="avp-form" method="post" action="/mentorship/conduct.php">
                <input type="hidden" name="csrf" value="<?= e($bCsrf) ?>"><input type="hidden" name="op" value="self_report">
                <label class="avp-form-wide">From the catalogue
                  <select name="action" required>
<?php foreach ($bPick as $k => $lines): ?>
                    <optgroup label="<?= $k === 'fine' ? 'Fines' : 'Deductions' ?>">
<?php foreach ($lines as $id => $label): ?>                      <option value="<?= e($k . ':' . $id) ?>"><?= e($label) ?></option>
<?php endforeach; ?>
                    </optgroup>
<?php endforeach; ?>
                  </select></label>
                <label>The day <input type="date" name="occurred_on" required max="<?= e(gmdate('Y-m-d')) ?>" value="<?= e(gmdate('Y-m-d')) ?>"></label>
                <label class="avp-form-wide">What happened <textarea name="evidence" rows="3" minlength="<?= Conduct::EVIDENCE_MIN ?>" required placeholder="When, where, and what you did"></textarea></label>
                <button class="avp-btn avp-btn--ink avp-form-wide" type="submit">Report it</button>
              </form>
            </div>
          </section>
<?php endif; ?>
        </div>
      </section>
