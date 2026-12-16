<?php
/**
 * portal/views/membership.php — Membership / Account (design: Afrovanguard
 * Portal v2, view "membership").
 *
 * Membership dues (org members with a dues record), the membership or account
 * details, "Your card" (portal/_card.php: the member ID card and its photo),
 * and the Continental Scaling Plan. Dues fee amounts are deliberately not
 * shown here — only the member's own total and status; the offline form
 * names the price because the member is about to pay it.
 *
 * Hooks kept for portal/dues-pay.js: #membership[data-csrf], [data-dues-pay],
 * .dues-msg, #duesOffline form, .dues-off-msg, .dues-off-list.
 */
declare(strict_types=1);
?>
      <section class="pview avp-view avp-membership" id="view-membership" data-view="membership" hidden aria-labelledby="avpMemH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpMemH"><?= $isOrg ? 'Membership' : 'Account' ?></h1></div>
        <div class="avp-stack">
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
          <section class="avp-card avp-dues dues-<?= e($duesState) ?>" id="membership" data-csrf="<?= e($duesCsrf) ?>" aria-labelledby="avpDuesH">
            <div class="avp-card-head"><h2 id="avpDuesH">Membership dues</h2><span class="avp-chip avp-chip--<?= e($duesTone) ?>"><?= e($duesPill) ?></span></div>
            <div class="avp-card-body avp-dues-body">
<?php if ($duesTotal > 0): ?>
              <div class="avp-dues-total"><span>Total dues paid</span><strong class="av-num">₦<?= number_format($duesTotal) ?></strong><span class="avp-dues-n av-num">· <?= $duesN ?> payment<?= $duesN === 1 ? '' : 's' ?></span></div>
<?php endif; ?>
<?php if ($duesOweN > 0): ?>
              <div class="avp-dues-owe">
                <span>Owed since <?= e(date('j M Y', (int) strtotime((string) $duesOwe['since']))) ?></span>
                <strong class="av-num">₦<?= number_format((int) $duesOwe['amount_ngn']) ?></strong>
                <span class="av-num"><?= $duesOweN ?> month<?= $duesOweN === 1 ? '' : 's' ?> of dues</span>
              </div>
              <p class="avp-note">Dues fall due every month. A payment covers the oldest month owed first.</p>
<?php endif; ?>
<?php if (!empty($dues['lifetime'])): ?>
              <p class="avp-dues-line is-ok">✓ <strong>Lifetime membership</strong> — no dues due.</p>
<?php elseif ($duesState === 'active'): ?>
              <p class="avp-dues-line is-ok">✓ Paid<?= $duesPT ? ' through ' . e($duesPT) : '' ?>.</p>
<?php elseif ($duesState === 'overdue'): ?>
              <p class="avp-dues-line is-warn">Lapsed<?= $duesPT ? ' on ' . e($duesPT) : '' ?> — please renew.</p>
<?php elseif ($duesState === 'due_soon'): ?>
              <p class="avp-dues-line is-warn">Renew soon to stay current.</p>
<?php endif; ?>
<?php if ($duesCanPay): ?>
              <div class="avp-row-btns">
<?php if ($duesOweN > 0): ?>
                <button type="button" class="avp-btn avp-btn--ink" data-dues-pay data-period="arrears">Pay what’s owed — ₦<?= number_format((int) $duesOwe['amount_ngn']) ?></button>
<?php endif; ?>
                <button type="button" class="avp-btn<?= ($duesState === 'active' || $duesOweN > 0) ? '' : ' avp-btn--ink' ?>" data-dues-pay data-period="year"><?= $duesState === 'active' ? 'Renew a year' : 'Pay a year' ?></button>
                <button type="button" class="avp-btn" data-dues-pay data-period="month"><?= $duesRecurring ? 'Monthly' : 'Pay a month' ?></button>
              </div>
              <p class="avp-msg dues-msg" role="status" hidden></p>
<?php else: ?>
              <p class="avp-box">Online payment isn’t available yet. If you cannot wait, ask the office: offline payment can be opened for you.</p>
<?php endif; ?>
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
          </section>
<?php endif; ?>

          <section class="avp-card"<?= ($isOrg && $dues) ? '' : ' id="membership"' ?> aria-labelledby="avpDetH">
            <div class="avp-card-head"><h2 id="avpDetH"><?= $isOrg ? 'Membership details' : 'Account details' ?></h2><span class="avp-chip avp-chip--<?= $isOrg ? 'green' : 'indigo' ?>"><?= $isOrg ? 'Active' : 'Learner' ?></span></div>
            <dl class="avp-dl">
              <div><dt>Name</dt><dd><?= e($u['name']) ?></dd></div>
              <div><dt>Email</dt><dd><?= e($u['email']) ?></dd></div>
<?php /* Recorded by the office (Studio → Members, or the NGV console), not here. */
      $bday = Birthdays::of((int) $u['id']); if ($bday): ?>
              <div><dt>Birthday</dt><dd><?= e(Birthdays::label($bday)) ?></dd></div>
<?php endif; ?>
<?php /* The ID they hold — an NGV ID only for a vanguard's NGV number. */
      require_once AV_ROOT . '/lib/IdCard.php';
      $myId = IdCard::printedId((int) $u['id']);
      if ($myId !== ''): ?>
              <div><dt><?= e(IdCard::kindLabel($myId)) ?></dt><dd class="av-num"><?= e($myId) ?></dd></div>
<?php endif; ?>
<?php if ($isNgv): ?>
              <div><dt>Programme</dt><dd>NextGen Vanguard<?= $ngvVars['myTrack'] !== '' ? ' · ' . e((string) $ngvVars['myTrack']) : '' ?></dd></div>
              <div><dt>NGV account</dt><dd><a href="#ngv-account" data-goto="ngv-account"><?= $ngvOwed > 0 ? '₦' . number_format($ngvOwed) . ' outstanding →' : 'All clear →' ?></a></dd></div>
<?php endif; ?>
<?php if ($hasGate): ?>
              <div><dt>CACENTRE gate</dt><dd><a href="#attendance" data-goto="attendance"><?= $gateWhy === '' ? 'Pass ready →' : 'Not allowed in — see why →' ?></a></dd></div>
<?php endif; ?>
              <div><dt><?= $isOrg ? 'Access' : 'Account' ?></dt><dd><?= $isOrg ? e($accessLevel) : 'Learner' ?></dd></div>
            </dl>
          </section>

<?php require AV_ROOT . '/portal/_card.php'; ?>

<?php if (class_exists('MeetingDiary')):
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
<?php endif; ?>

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

<?php if (class_exists('Nudges')): ?>
          <!-- Which reminders are emailed (lib/Nudges.php). The bell always rings;
               deadline reminders are always emailed. -->
          <section class="avp-card" id="reminderPrefs" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpRemH">
            <div class="pcard-head"><h2 id="avpRemH">Reminders</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Reminders always appear in your bell. Choose which are emailed as well.</p>
<?php foreach (Nudges::prefs((int) $u['id']) as $np): ?>
              <label class="avp-chk"><input type="checkbox" data-nudge="<?= e($np['key']) ?>"<?= $np['email'] ? ' checked' : '' ?><?= $np['locked'] ? ' disabled' : '' ?>> <?= e($np['label']) ?></label>
<?php endforeach; ?>
              <p class="avp-msg" data-nudge-msg role="status" hidden></p>
            </div>
          </section>
          <script src="/portal/reminder-prefs.js" defer></script>
<?php endif; ?>

<?php if (class_exists('Engage')):
    $ep = Engage::prefs((int) $u['id']);
    $epSms = EngageChannels::available('sms'); $epWa = EngageChannels::available('whatsapp'); $epPhone = $ep['phone'] !== '';
    $epCh = static fn(string $c): string => in_array($c, $ep['channels'], true) ? ' checked' : ''; ?>
          <!-- Messages from Afrovanguard (lib/Engage.php): the daily affirmation, the weekly
               digest and the welcome series — how they reach you, when, or a pause. -->
<?php if (class_exists('MemberBreak')):
    $brToday = class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d');
    $br = MemberBreak::state((int) ($u['id'] ?? 0), $brToday); $brOn = $br['break']; ?>
          <section class="avp-card" id="breakCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpBrH">
            <div class="pcard-head"><h2 id="avpBrH">Taking a break</h2><?php if ($brOn): ?><span class="avp-chip avp-chip--gold">On a break</span><?php endif; ?></div>
            <div class="pcard-body">
<?php if ($brOn): ?>
              <p><?= $brOn['source'] === 'auto' ? 'We marked you as taking a break after a long quiet spell.' : 'You are taking a break' ?><?= $brOn['until_on'] !== '' ? ' until ' . e(date('j F Y', strtotime($brOn['until_on']))) : '' ?>. Your history is kept, and meetings held while you are away do not count against you.</p>
              <p class="pcard-note">Ready to come back? Start with one small step:</p>
              <ul class="avp-steps"><?php foreach ($br['steps'] as $st): ?><li><a href="<?= e($st['url']) ?>"><?= e($st['label']) ?></a></li><?php endforeach; ?></ul>
              <button type="button" class="pbtn pbtn-gold" data-br-end>End my break</button>
<?php else: ?>
              <p class="pcard-note">Life gets busy. Take a break and nothing is lost: your history stays, meeting invitations pause, and missed meetings do not count against your commitment. Tasks already given to you stay yours. After 90 days with no activity we mark a break for you, after a reminder at 75.</p>
              <label class="avp-fld">Until (optional) <input type="date" name="br_until" min="<?= e(date('Y-m-d', strtotime($brToday . ' +1 day'))) ?>" max="<?= e($br['max_until']) ?>"></label>
              <label class="avp-fld">A note for the team (optional) <input type="text" name="br_note" maxlength="300"></label>
              <button type="button" class="pbtn" data-br-take>Take a break</button>
<?php endif; ?>
              <p class="avp-msg" data-br-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/break.js')) ?>" defer></script>
<?php endif; ?>
          <section class="avp-card" id="engagePrefs" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpEngH">
            <div class="pcard-head"><h2 id="avpEngH">Messages from Afrovanguard</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Everything below also appears in your portal. Choose what is sent to you as well, and how.</p>
              <fieldset class="avp-fs">
                <legend>What to send me</legend>
                <label class="avp-chk"><input type="checkbox" name="affirm"<?= $ep['affirm'] ? ' checked' : '' ?>> Today’s affirmation, each morning</label>
                <label class="avp-fld avp-fld--inline">At <input type="time" name="affirm_at" value="<?= e($ep['affirm_at']) ?>" step="300" aria-describedby="epTz"> <span id="epTz" class="pcard-note">your time (<?= e($ep['tz']) ?>)</span></label>
                <label class="avp-chk"><input type="checkbox" name="digest"<?= $ep['digest'] ? ' checked' : '' ?>> The weekly digest, on Monday morning</label>
                <label class="avp-chk"><input type="checkbox" name="onboarding"<?= $ep['onboarding'] ? ' checked' : '' ?>> Welcome messages in my first two weeks</label>
              </fieldset>
              <fieldset class="avp-fs">
                <legend>How to reach me</legend>
                <label class="avp-chk"><input type="checkbox" name="channel" value="email"<?= $epCh('email') ?>> Email</label>
                <label class="avp-chk"><input type="checkbox" name="channel" value="sms"<?= $epCh('sms') ?><?= !$epSms || !$epPhone ? ' disabled' : '' ?>> SMS</label>
                <label class="avp-chk"><input type="checkbox" name="channel" value="whatsapp"<?= $epCh('whatsapp') ?><?= !$epWa || !$epPhone ? ' disabled' : '' ?>> WhatsApp</label>
<?php if ((!$epSms && !$epWa)): ?>                <p class="pcard-note">SMS and WhatsApp are not available yet.</p>
<?php elseif (!$epPhone): ?>                <p class="pcard-note">To get SMS or WhatsApp, add your phone number: ask an admin in Requests above.</p>
<?php endif; ?>
              </fieldset>
              <label class="avp-fld">Pause everything until <input type="date" name="paused_until" value="<?= e($ep['paused_until']) ?>" min="<?= e(Engage::hqToday()) ?>" aria-describedby="epPauseH"></label>
              <p class="pcard-note" id="epPauseH">Taking a break? Nothing is sent until the day after this. Clear the date to resume.</p>
              <button type="button" class="pbtn pbtn-gold" data-ep-save>Save message settings</button>
              <p class="avp-msg" data-ep-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/engage-prefs.js')) ?>" defer></script>
<?php endif; ?>

          <!-- Your People profile (portal/people-listing.php, lib/PersonRecord.php): whether you are on the
               public People page, and whether your tasks, projects and journey show on your profile. -->
          <section class="avp-card" id="pplCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpPplH" hidden>
            <div class="pcard-head"><h2 id="avpPplH">Your People profile</h2></div>
            <div class="pcard-body">
              <p class="pcard-note" data-ppl-state></p>
              <p data-ppl-listing><button class="btn btn-outline btn-sm" type="button" data-ppl-act="on">Show me on the People page</button>
                <button class="btn btn-ghost btn-sm" type="button" data-ppl-act="off">Take me off the People page</button></p>
              <div class="pcard-note" data-ppl-seo hidden>
                <p data-ppl-seo-state></p>
                <ul data-ppl-seo-list></ul>
              </div>
              <p class="pcard-note" data-ppl-held hidden></p>
              <form data-ppl-details>
                <label class="avp-fld"><span>Profession <strong class="ppl-imp">Important</strong></span><input type="text" name="profession" maxlength="120" autocomplete="organization-title" placeholder="e.g. Civil engineer, nurse, lawyer, student of economics" aria-describedby="pplProfH" /></label>
                <p class="pcard-note" id="pplProfH">What you do for a living. It shows under your name on your profile, and people find you by it.</p>
                <label class="avp-fld"><span>Tagline (a short line under your name)</span><input type="text" name="tagline" maxlength="160" autocomplete="off" /></label>
                <label class="avp-fld"><span>Where you are (optional)</span><input type="text" name="location" maxlength="120" autocomplete="off" placeholder="e.g. Ikeja, Lagos" /></label>
                <fieldset class="avp-fld"><legend>Photo on your profile</legend>
                  <label><input type="radio" name="photo" value="keep" checked /> Keep it as it is</label>
                  <label data-ppl-cardphoto><input type="radio" name="photo" value="card" /> Use the photo on my member card</label>
                  <label><input type="radio" name="photo" value="none" /> No photo (your initials show instead)</label>
                </fieldset>
                <p class="pcard-note">Your name and post are set by the Studio. Ask them if either is wrong.</p>
                <button class="btn btn-outline btn-sm" type="submit">Save my details</button>
              </form>
              <form data-ppl-bio>
                <label class="avp-fld"><span>Your bio</span><textarea name="bio" rows="5" maxlength="<?= Bio::MAX ?>" aria-describedby="pplBioH" data-bio></textarea></label>
                <p class="pcard-note" id="pplBioH">A few lines about you, shown on your profile. Leave it empty and your profile shows a sentence about your post instead.</p>
                <div data-ppl-ai hidden>
                  <label class="avp-fld"><span>Anything the draft should mention? (optional)</span><input type="text" name="notes" maxlength="600" autocomplete="off" placeholder="What you do, what you care about, what you studied…" /></label>
                  <p class="pcard-note">The draft uses your post, how long you have been with us, your record if it shows, and what you type here. It only fills the box: nothing shows on your profile until you save.</p>
                  <button class="btn btn-outline btn-sm" type="button" data-ppl-draft>Draft my bio with AI</button>
                </div>
                <button class="btn btn-outline btn-sm" type="submit">Save my bio</button>
              </form>
              <div data-ppl-activity hidden>
                <p class="pcard-note">Your profile fills itself in from your work here: member since, tasks completed, projects executed (led, collaborative and solo), certificates, and your journey. It shows counts, never task or goal names.</p>
                <p><button class="btn btn-outline btn-sm" type="button" data-ppl-act="activity_hide">Hide my activity</button>
                  <button class="btn btn-outline btn-sm" type="button" data-ppl-act="activity_show">Show my activity</button>
                  <a class="btn btn-ghost btn-sm" data-ppl-view href="/people/">View my profile</a></p>
                <form data-ppl-soc>
                  <p class="pcard-note">Your links show on your profile, as icons under your name and in "Get in touch". Leave a box empty to remove it.</p>
<?php foreach (AV_TEAM_SOCIALS as $sk => $sn): ?>
                  <label class="avp-fld"><span><?= e($sn) ?></span><input type="text" inputmode="url" spellcheck="false" name="<?= e($sk) ?>" maxlength="300" placeholder="<?= e(in_array($sk, AV_TEAM_OPEN_LINKS, true) ? 'https://…' : 'https://' . AV_TEAM_SOCIAL_HOSTS[$sk][0] . '/…') ?>" autocomplete="off" /></label>
<?php endforeach; ?>
                  <label class="avp-fld"><span>Public email (optional)</span><input type="email" name="email" maxlength="190" autocomplete="off" /></label>
                  <button class="btn btn-outline btn-sm" type="submit">Save my links</button>
                </form>
              </div>
              <p><button class="btn btn-ghost btn-sm" type="button" data-ppl-act="remove">Remove my profile</button></p>
              <p class="avp-msg" data-ppl-msg role="status" hidden></p>
            </div>
          </section>
          <script src="<?= e(av_asset('/portal/people-profile.js')) ?>" defer></script>
          <script src="<?= e(av_asset('/assets/site/bio-count.js')) ?>" defer></script>

<?php if (class_exists('PrivacyRequests')): ?>
          <!-- Your data (audit L6, lib/PrivacyRequests.php): a copy at any time; a correction or erasure is a request we answer within 30 days. -->
          <section class="avp-card" id="privacyCard" data-csrf="<?= e(av_csrf_token()) ?>" aria-labelledby="avpPrivH">
            <div class="pcard-head"><h2 id="avpPrivH">Your data</h2></div>
            <div class="pcard-body">
              <p class="pcard-note">Download everything we hold about you, at any time. Passwords and security codes are never included.</p>
              <p><a class="btn btn-outline btn-sm" href="/portal/privacy.php?download=1" download>Download my data</a></p>
              <form data-priv-kind="correct">
                <label class="avp-fld"><span>Something wrong? Say what, and what it should be.</span><textarea rows="2" maxlength="2000" minlength="10" required></textarea></label>
                <button class="btn btn-outline btn-sm" type="submit">Ask for a correction</button>
              </form>
              <form data-priv-kind="erase">
                <p class="pcard-note">You can ask us to erase your account. We answer within 30 days. Money records stay, without your name, because the law requires them.</p>
                <button class="btn btn-ghost btn-sm" type="submit">Ask to erase my account</button>
              </form>
              <ul data-priv-list hidden></ul>
              <p class="avp-msg" data-priv-msg role="status" hidden></p>
            </div>
          </section>
          <script src="/portal/privacy.js" defer></script>
<?php endif; ?>

          <!-- Money is asked for in Finance requests (views/requests.php). One
               card, one id: every view is rendered into the same document, so
               a second copy would be a duplicate id. -->
          <p class="pcard-note">Paid for something, or need something bought?
            <a href="#requests" data-goto="requests">Ask finance for money in Finance requests →</a></p>


<?php if ($isOrg): ?>
          <section class="avp-plan" aria-labelledby="avpPlanH">
            <div class="avp-plan-head"><h2 id="avpPlanH">Continental Scaling Plan</h2><span class="avp-chip avp-chip--solid">Members only</span></div>
            <p>The 2026–2040 strategic plan to one million incorruptible C-Level leaders — the phase-by-phase CACENTRE growth path, output targets and org structure.</p>
            <a class="avp-btn avp-btn--paper" href="/blueprint">Read the plan →</a>
          </section>
<?php endif; ?>
        </div>
      </section>
