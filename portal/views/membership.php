<?php
/**
 * portal/views/membership.php — Membership / Account (design: Afrovanguard
 * Portal v2, view "membership").
 *
 * Membership dues (org members with a dues record), the membership or account
 * details, "Your card" (portal/_card.php: the member ID card and its photo),
 * commitment and certificates, asking for a change, and the Continental Scaling
 * Plan. Reminders, messages, a break, the People profile and your data moved to
 * Settings (portal/views/settings.php, ADR 0096). Dues fee amounts are deliberately not
 * shown here — only the member's own total and status; the offline form
 * names the price because the member is about to pay it.
 *
 * Hooks kept for portal/dues-pay.js: #membership[data-csrf], [data-dues-pay],
 * .dues-msg, #duesOffline form, .dues-off-msg, .dues-off-list.
 */
declare(strict_types=1);
?>
      <section class="pview avp-view avp-membership" id="view-membership" data-view="membership" hidden aria-labelledby="avpMemH">
<?php $mIco = static fn(string $d): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
      $mCv   = '<svg class="avr-cv" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
      $mJoin = $isOrg && class_exists('MemberRoster') ? MemberRoster::joined((int) $u['id']) : null;
      $mRec  = $isOrg && class_exists('MemberRoster') ? MemberRoster::get((int) $u['id']) : null;
      $mCirc = null;
      if ($isOrg && class_exists('Circles')) { try { $mp = Circles::placeOf((int) $u['id']); $mCirc = $mp ? Circles::get((int) $mp['circle_id']) : null; } catch (Throwable $e) { $mCirc = null; } }
      $mCircName = $mCirc ? (string) ($mCirc['name'] ?? '') : '';
      $mLine = array_filter([$mJoin && $mJoin['year'] !== '' ? 'Member since ' . ($mJoin['exact'] ? date('F Y', (int) strtotime($mJoin['date'] . ' 00:00:00 UTC')) : $mJoin['year']) : ($isOrg ? '' : 'Learner'), $mCircName !== '' ? $mCircName . ' Circle' : (string) ($mRec['centre'] ?? '')]);
      /* Masked on screen, as the approved design shows them: this page is often open in a hall. */
      $mMaskPhone = static function (string $p): string { $p = trim($p); return strlen($p) > 8 ? substr($p, 0, 4) . ' ··· ' . substr($p, -4) : $p; };
      $mMaskMail  = static function (string $m): string { $at = strpos($m, '@'); return $at > 1 ? substr($m, 0, 1) . '···' . substr($m, $at) : $m; };
      /* A row: coloured square, label (and a line under it), value, and a chevron when it opens something. */
      $mRow = static function (string $sq, string $icon, string $label, string $value, string $open = '', string $sub = '', string $href = '') use ($mCv): string {
          $inner = '<span class="avr-sq avr-sq--' . $sq . '">' . $icon . '</span><span class="avr-t"><b>' . e($label) . '</b>' . ($sub !== '' ? '<small>' . e($sub) . '</small>' : '') . '</span><span class="avr-v">' . $value . '</span>';
          if ($href !== '') return '<li><a class="avr-row" href="' . e($href) . '" data-goto="' . e(ltrim($href, '#')) . '">' . $inner . $mCv . '</a></li>';
          if ($open !== '') return '<li><button type="button" class="avr-row" data-mem-open="' . e($open) . '">' . $inner . $mCv . '</button></li>';
          return '<li><div class="avr-row">' . $inner . '</div></li>';
      }; ?>
        <?php /* The approved You page (owner, 2026-12-27): who you are, your dues, About you, Contact, Your membership. */ ?>
        <div class="avr-me">
          <div class="avr-me-av"><?php if ($navPhoto !== ''): ?><img src="<?= e($navPhoto) ?>" alt=""><?php else: ?><?= e($pInitials) ?><?php endif; ?></div>
          <h1 class="avp-h1" id="avpMemH"><?= e(trim((string) $u['name'])) ?></h1>
          <p class="avr-me-s"><?= e(implode(' · ', $mLine)) ?></p>
          <button type="button" class="avr-me-a" data-mem-open="mem-card-tab"><?= $navPhoto !== '' ? 'Change photo' : 'Add a photo' ?></button>
        </div>
<?php $memCommit = class_exists('MeetingDiary'); /* Four tabs (portal/view-tabs.js, ADR 0100): the page was 7–9 screens. */ ?>
        <div class="coi-tabs avr-hidden-tabs" role="tablist" aria-label="<?= $isOrg ? 'Membership' : 'Account' ?>" data-pv-tabs>
          <button type="button" class="coi-tab" role="tab" id="mem-dues-tab" aria-controls="mem-dues" aria-selected="true"><?= $isOrg ? 'Dues and details' : 'Details' ?></button>
          <button type="button" class="coi-tab" role="tab" id="mem-card-tab" aria-controls="mem-card" aria-selected="false" tabindex="-1">Your card</button>
<?php if ($memCommit): ?>          <button type="button" class="coi-tab" role="tab" id="mem-commit-tab" aria-controls="mem-commit" aria-selected="false" tabindex="-1">Commitment</button>
<?php endif; ?>          <button type="button" class="coi-tab" role="tab" id="mem-ask-tab" aria-controls="mem-ask" aria-selected="false" tabindex="-1">Ask for a change</button>
        </div>
        <div class="avp-stack" id="mem-dues" role="tabpanel" aria-labelledby="mem-dues-tab" tabindex="-1">
<?php
/* Somebody on one of our addresses who is NOT a member. The address used to
   be enough on its own; it no longer is, and seeing "Learner" with no reason
   reads as a fault in the software rather than a step nobody has taken yet.
   Say which it is. */
$mvPending = !$isOrg && class_exists('LmsAuth') && LmsAuth::isOrgEmail((string) ($u['email'] ?? ''))
          && !(class_exists('MemberVerification') && MemberVerification::isDeclined((int) $u['id']));
if ($mvPending): ?>
          <section class="avp-card" aria-labelledby="avpVerH">
            <div class="avp-card-head"><h2 id="avpVerH">Membership not confirmed yet</h2><span class="avp-chip avp-chip--gold">Waiting</span></div>
            <div class="avp-card-body">
              <p class="avp-note">You are signed in, and everything in Learning and the Diary is yours. Membership is a separate thing somebody at the office confirms — having an Afrovanguard address does not decide it on its own.</p>
              <p class="avp-note">You are on their list. If it has been a while, or you believe this is wrong, say so and they will put it right.</p>
            </div>
          </section>
<?php endif; ?>
<?php if ($isOrg && $dues):
    $duesPT   = $dues['paid_through'] ? date('j M Y', (int) strtotime((string) $dues['paid_through'])) : null;
    $duesPill = ['active' => 'Current', 'due_soon' => 'Due soon', 'overdue' => 'Overdue', 'none' => 'Not paid'][$duesState] ?? 'Dues';
    if (!empty($dues['lifetime'])) $duesPill = 'Lifetime';
    $duesTone = (!empty($dues['lifetime']) || $duesState === 'active') ? 'green' : ($duesState === 'overdue' ? 'red' : 'gold');
    $duesCanPay = !empty($dues['payable']) && empty($dues['lifetime']);
    $duesRecurring = defined('AV_DUES_PLAN_CODE') && AV_DUES_PLAN_CODE;
    $duesN = (int) ($dues['payments_count'] ?? 0);
    /* Behind: months fallen due and not paid (Membership::arrears). */
    $duesOwe = (array) ($dues['arrears'] ?? []);
    $duesOweN = (int) ($duesOwe['months'] ?? 0);
    if ($duesOweN > 0) { $duesPill = 'Behind'; $duesTone = 'red'; }
?>
<?php
    /* Where they stand, in one line and one number (portal/system.css). */
    if (!empty($dues['lifetime']))      { $duesBig = 'Lifetime member'; $duesSub = 'No dues are due, ever.'; $duesTxt = true; }
    elseif ($duesOweN > 0)              { $duesBig = '₦' . number_format((int) $duesOwe['amount_ngn']); $duesSub = $duesOweN . ' month' . ($duesOweN === 1 ? '' : 's') . ' of dues, owed since ' . date('j M Y', (int) strtotime((string) $duesOwe['since'])) . '. A payment covers the oldest month owed first.'; $duesTxt = false; }
    elseif ($duesState === 'active')    { $duesBig = $duesPT ? 'Paid through ' . $duesPT : 'Paid up'; $duesSub = 'You are a member in good standing.'; $duesTxt = true; }
    elseif ($duesState === 'overdue')   { $duesBig = 'Lapsed' . ($duesPT ? ' on ' . $duesPT : ''); $duesSub = 'Renew to stay a verified member.'; $duesTxt = true; }
    elseif ($duesState === 'due_soon')  { $duesBig = $duesPT ? 'Due ' . $duesPT : 'Due soon'; $duesSub = 'Renew soon to stay current.'; $duesTxt = true; }
    else                                { $duesBig = 'Not paid yet'; $duesSub = 'Pay your first dues to become a verified member.'; $duesTxt = true; }
?>
          <section class="avr-box avr-hero avp-dues dues-<?= e($duesState) ?>" id="membership" data-csrf="<?= e($duesCsrf) ?>" aria-labelledby="avpDuesH">
            <div class="avr-hero-main">
              <p class="avr-hero-k" id="avpDuesH">Dues</p>
              <p class="avr-hero-v avr-hero-v--word"><?= e($duesOweN > 0 ? $duesBig . ' owed' : $duesBig) ?></p>
              <p class="avr-hero-s"><?= e($duesOweN > 0 ? $duesOweN . ' month' . ($duesOweN === 1 ? '' : 's') . ' of dues, since ' . date('j F Y', (int) strtotime((string) $duesOwe['since'])) . '.' : $duesSub) ?><?= $duesCanPay ? '' : ' Online payment isn’t open yet: the office can take it.' ?></p>
<?php if ($duesCanPay && $duesOweN === 0 && $duesState !== 'active'): ?>
              <button type="button" class="avr-textbtn" data-dues-pay data-period="year">Pay a year instead</button>
<?php endif; ?>
              <p class="avp-msg dues-msg" role="status" hidden></p>
<?php /* Paystack first: offline only under an exception a Super Admin opened for them (lib/OfflinePayments.php). */ ?>
<?php if (empty($dues['lifetime']) && class_exists('OfflinePayments') && OfflinePayments::openException((int) ($u['id'] ?? 0), 'dues') !== null): ?>
              <details class="avp-disclose" id="duesOffline">
                <summary>Paid by transfer, cash or POS? Send the receipt<span class="avp-disclose-i" aria-hidden="true">+</span></summary>
                <div class="avp-disclose-body">
                  <p class="avp-note">Your dues are credited once the receipt is checked — the amount, the date, and that it went to Afrovanguard. A receipt can be used once.</p>
                  <form class="avp-form dues-off-form" novalidate>
                    <label>For<select name="months"><?php if ($duesOweN > 0 && $duesOweN !== 12 && $duesOweN <= Membership::MAX_MONTHS): ?><option value="<?= $duesOweN ?>" data-amount="<?= (int) OfflinePayments::duesPrice($duesOweN) ?>">What’s owed, <?= $duesOweN ?> month<?= $duesOweN === 1 ? '' : 's' ?> — ₦<?= number_format(OfflinePayments::duesPrice($duesOweN)) ?></option><?php endif; ?><option value="12" data-amount="<?= (int) OfflinePayments::duesPrice(12) ?>">A year — ₦<?= number_format(OfflinePayments::duesPrice(12)) ?></option><option value="1" data-amount="<?= (int) OfflinePayments::duesPrice(1) ?>">A month — ₦<?= number_format(OfflinePayments::duesPrice(1)) ?></option></select></label>
                    <label>Amount paid (₦)<input name="amount" type="number" min="1" required value="<?= (int) OfflinePayments::duesPrice($duesOweN > 0 && $duesOweN <= Membership::MAX_MONTHS ? $duesOweN : 12) ?>"></label>
                    <label>How<select name="method"><option value="transfer">Bank transfer</option><option value="cash">Cash</option><option value="pos">POS</option><option value="deposit">Bank deposit</option></select></label>
                    <label>Day paid<input name="paid_on" type="date" max="<?= gmdate('Y-m-d') ?>"></label>
                    <label>Reference on the receipt (optional)<input name="reference" maxlength="80"></label>
                    <label>Receipt, slip or bank alert<input name="evidence" type="file" accept="image/*,application/pdf" required></label>
                    <button type="submit" class="avp-btn avp-btn--ink avp-form-wide">Send for checking</button>
                  </form>
                  <p class="avp-msg dues-off-msg" role="status" hidden></p>
                  <div class="avp-off-list dues-off-list" aria-live="polite"></div>
                </div>
              </details>
<?php endif; ?>
            </div>
<?php if ($duesCanPay): ?>
<?php if ($duesOweN > 0): ?>
            <button type="button" class="avr-pill" data-dues-pay data-period="arrears">Pay ₦<?= number_format((int) $duesOwe['amount_ngn']) ?></button>
<?php elseif ($duesState === 'active'): ?>
            <button type="button" class="avr-pill avr-pill--quiet" data-dues-pay data-period="year">Renew a year</button>
<?php else: ?>
            <button type="button" class="avr-pill" data-dues-pay data-period="month"><?= $duesRecurring ? 'Pay monthly' : 'Pay a month' ?></button>
<?php endif; ?>
<?php endif; ?>
          </section>
<?php endif; ?>

<?php $bday = Birthdays::of((int) $u['id']);
      require_once AV_ROOT . '/lib/IdCard.php'; $myId = IdCard::printedId((int) $u['id']);
      $mWork  = trim((string) ($mRec['profession'] ?? ''));
      $mPhone = trim((string) ($mRec['phone'] ?? ''));
      $mLevel = (string) ($mRec['level'] ?? '');
      $mAdd   = '<span class="avr-v--add">Add</span>'; ?>
          <section class="avr-box"<?= ($isOrg && $dues) ? '' : ' id="membership"' ?> aria-labelledby="avpDetH">
            <div class="avr-bh"><h2 id="avpDetH">About you</h2><p>Members see this on your profile.</p></div>
            <ul class="avr-list">
              <?= $mRow('blue', $mIco('M12 4.5a3.8 3.8 0 1 1 0 7.6 3.8 3.8 0 0 1 0-7.6zM4.5 20c1.2-3.8 4-5.5 7.5-5.5s6.3 1.7 7.5 5.5'), 'Name', e((string) $u['name']), 'mem-ask-tab') ?>
              <?= $mRow('red', $mIco('M4 5.5h16v14.5H4zM4 10h16M8.5 3.5v4M15.5 3.5v4'), 'Birthday', $bday ? e(preg_replace('/\s\d{4}$/', '', Birthdays::label($bday))) : $mAdd, 'mem-ask-tab', $bday ? 'Members see the day, not the year' : '') ?>
<?php if ($isOrg): ?>
              <?= $mRow('grey', $mIco('M3.5 7a2 2 0 0 1 2-2h4l2 2h7a2 2 0 0 1 2 2v8.5a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z'), 'Work', $mWork !== '' ? e($mWork) : $mAdd, 'mem-ask-tab') ?>
<?php endif; ?>
            </ul>
          </section>

          <section class="avr-box" aria-labelledby="avpConH">
            <div class="avr-bh"><h2 id="avpConH">Contact</h2><p>Only the secretariat and your circle lead see these.</p></div>
            <ul class="avr-list">
<?php if ($isOrg): ?>
              <?= $mRow('green', $mIco('M8 3h8a1.5 1.5 0 0 1 1.5 1.5v15A1.5 1.5 0 0 1 16 21H8a1.5 1.5 0 0 1-1.5-1.5v-15A1.5 1.5 0 0 1 8 3zM11 18h2'), 'Phone', $mPhone !== '' ? e($mMaskPhone($mPhone)) : $mAdd, 'mem-ask-tab') ?>
<?php endif; ?>
              <?= $mRow('blue', $mIco('M3.5 5.5h17v13h-17zM4 7l8 6 8-6'), 'Email', e($mMaskMail((string) $u['email'])), '', '', '#settings') ?>
            </ul>
          </section>

          <section class="avr-box" aria-labelledby="avpYmH">
            <div class="avr-bh"><h2 id="avpYmH">Your membership</h2></div>
            <ul class="avr-list">
<?php if ($myId !== ''): ?>
              <?= $mRow('brown', $mIco('M3 5h18v14H3zM9 9.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM14 10h4M14 14h4'), IdCard::kindLabel($myId), '<span class="av-num">' . e($myId) . '</span>') ?>
<?php endif; ?>
<?php if ($isOrg): ?>
              <?= $mRow('gold', $mIco('M12 4a8 8 0 1 1 0 16 8 8 0 0 1 0-16zM12 9a3 3 0 1 1 0 6 3 3 0 0 1 0-6z'), 'Circle', $mCircName !== '' ? e($mCircName) : 'Not in one yet', '', '', '#cycles') ?>
<?php if ($mLevel !== '' && class_exists('Levels')): ?>
              <?= $mRow('orange', $mIco('M4 18l5-6 4 3 7-9M15 6h5v5'), 'Level', e(Levels::labelOf($mLevel)), $memCommit ? 'mem-commit-tab' : '') ?>
<?php endif; ?>
<?php endif; ?>
<?php if ($isNgv): ?>
              <?= $mRow('teal', $mIco('M5 21V4M5 4h12l-2 4 2 4H5'), 'NextGen Vanguard', $ngvOwed > 0 ? '<span class="avr-v--due">₦' . number_format($ngvOwed) . ' owed</span>' : 'All clear', '', (string) $ngvVars['myTrack'], '#ngv-account') ?>
<?php endif; ?>
<?php if ($hasGate): ?>
              <?= $mRow('teal', $mIco('M4 5h16v15H4zM3 10h18M9 15l2 2 4-4'), 'CACENTRE gate', $gateWhy === '' ? 'Pass ready' : '<span class="avr-v--due">Not allowed in</span>', '', '', '#attendance') ?>
<?php endif; ?>
            </ul>
          </section>
        </div>
        <div class="avp-stack" id="mem-card" role="tabpanel" aria-labelledby="mem-card-tab" tabindex="-1">
          <button type="button" class="avn-back" data-mem-open="mem-dues-tab"><svg class="avn-back-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>Membership</button>
<?php require AV_ROOT . '/portal/_card.php'; ?>
        </div>

<?php if ($memCommit): ?>
        <div class="avp-stack" id="mem-commit" role="tabpanel" aria-labelledby="mem-commit-tab" tabindex="-1">
          <button type="button" class="avn-back" data-mem-open="mem-dues-tab"><svg class="avn-back-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>Membership</button>
<?php
    $cm = MeetingDiary::standing((int) ($u['id'] ?? 0), class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'));
    $cmRow = static function (array $q): string {
        if (!$q['has']) return '<p class="pcard-note">Nothing was expected of you in ' . e(str_replace('-', ' ', $q['quarter'])) . ' yet.</p>';
        return '<p class="avp-cpi"><strong class="avp-cpi-n">' . (int) $q['cpi'] . '</strong> of 1,000 · ' . e(ucfirst($q['tier'])) . ' · commitment ' . e((string) $q['commitment_pct']) . '%</p>'
             . '<p class="pcard-note">Attendance ' . (int) $q['attendance_points'] . ' points (' . (int) $q['meetings'] . ' of ' . (int) $q['meetings_expected'] . ' meetings and COI sessions) · Delivery ' . (int) $q['delivery_points'] . ' points (' . (int) $q['tasks'] . ' of ' . (int) $q['tasks_due'] . ' tasks by the agreed date)</p>';
    }; ?>
          <!-- Your commitment and certificates (lib/MeetingDiary.php, ADR 0032): the CPI so far this
               quarter, last quarter's, and the certificates earned. 500 earns the quarter's certificate. -->
          <section class="avp-card" id="commitmentCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpCmH">
            <div class="pcard-head"><h2 id="avpCmH">Your commitment and certificates</h2></div>
            <div class="pcard-body">
              <h3 class="avp-h3">This quarter so far (<?= e(str_replace('-', ' ', $cm['current']['quarter'])) ?>)</h3>
              <?= $cmRow($cm['current']) ?>
<?php if ($cm['current']['has'] && !$cm['current']['passed']): ?>              <p class="pcard-note"><?= (int) $cm['pass'] - (int) $cm['current']['cpi'] ?> more points reach <?= (int) $cm['pass'] ?>, the line for this quarter’s certificate.</p>
<?php endif; ?>
              <h3 class="avp-h3">Last quarter (<?= e(str_replace('-', ' ', $cm['previous']['quarter'])) ?>)</h3>
              <?= $cmRow($cm['previous']) ?>
<?php if ($cm['may_issue']): ?>              <button type="button" class="pbtn pbtn-gold" data-cm-issue>Issue my certificate</button>
<?php endif; ?>
              <h3 class="avp-h3">Your certificates</h3>
<?php if ($cm['certificates']): ?>              <ul class="avp-certs"><?php foreach ($cm['certificates'] as $c): ?><li><a href="/certificates/commitment.php?serial=<?= e(rawurlencode($c['serial'])) ?>"><?= e(str_replace('-', ' ', $c['quarter'])) ?></a> · CPI <?= (int) $c['cpi'] ?>, <?= e(ucfirst($c['tier'])) ?> · <span class="pcard-note"><?= e($c['serial']) ?></span></li><?php endforeach; ?></ul>
              <p class="pcard-note">Each opens a page anyone can use to check it is genuine, and print it.</p>
<?php else: ?>              <p class="pcard-note">None yet. A CPI of 500 or more in a quarter earns one when it ends.</p>
<?php endif; ?>
              <p class="avp-msg" data-cm-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/commitment.js')) ?>" defer></script>
        </div>
<?php endif; ?>

        <div class="avp-stack" id="mem-ask" role="tabpanel" aria-labelledby="mem-ask-tab" tabindex="-1">
          <button type="button" class="avn-back" data-mem-open="mem-dues-tab"><svg class="avn-back-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>Membership</button>
<?php $mreqCentres = class_exists('Centres') ? Centres::names() : [];
      $mreqMe = class_exists('MemberRoster') ? MemberRoster::get((int) $u['id']) : null; ?>
          <!-- Asking for a change to your own record — another centre,
               corrected details, pausing or leaving. An admin decides in the
               Studio → Members → Approvals (lib/MemberRequests.php). -->
        <section class="avp-card" id="memberRequests" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpMreqH">
          <div class="pcard-head"><h2 id="avpMreqH">Ask for a change to your membership</h2></div>
          <div class="pcard-body">
            <form class="mr-form" data-mq-form novalidate>
              <label class="mr-wide">What are you asking for
                <select name="kind" data-mq-kind required>
<?php foreach (MemberRequests::KINDS as $k => $label): ?>
                  <option value="<?= e($k) ?>"><?= e($label) ?></option>
<?php endforeach; ?>
                </select>
              </label>
              <label class="mr-wide" data-mq-for="centre">Which centre
                <select name="centre">
                  <option value="">Choose a centre</option>
<?php foreach ($mreqCentres as $c): if ($mreqMe && mb_strtolower($c) === mb_strtolower((string) $mreqMe['centre'])) continue; ?>
                  <option value="<?= e($c) ?>"><?= e($c) ?></option>
<?php endforeach; ?>
                </select>
              </label>
              <p class="pcard-note" data-mq-for="centre"><?= $mreqMe && (string) $mreqMe['centre'] !== '' ? 'You are at ' . e((string) $mreqMe['centre']) . ' now.' : 'You are not at a centre yet.' ?></p>
              <label data-mq-for="details" hidden>Your name, as it should be <input name="name" maxlength="120" value="<?= e((string) ($mreqMe['name'] ?? '')) ?>" autocomplete="name"></label>
              <label data-mq-for="details" hidden>Your phone <input name="phone" inputmode="tel" maxlength="24" value="<?= e((string) ($mreqMe['phone'] ?? '')) ?>" autocomplete="tel"></label>
              <label class="mr-wide">Anything an admin should know <textarea name="message" rows="2" maxlength="1000" data-mq-message placeholder="I moved house and the Ayobo centre is nearer."></textarea></label>
              <button type="submit" class="pbtn pbtn-gold">Send to an admin</button>
            </form>
            <p class="enroll-msg" data-mq-msg role="status" hidden></p>
            <h3 class="avp-req-h3">Your requests</h3>
            <div data-mq-list aria-live="polite"><p class="pc-empty">Loading…</p></div>
          </div>
        </section>
        </div>

        <script src="<?= e(av_asset('/portal/view-tabs.js')) ?>" defer></script>
        <?php /* Rows ([data-mem-open]) open a panel through its visually hidden tab (portal/shell.js), so view-tabs.js stays the one place panels switch. */ ?>
      </section>
