<?php
/**
 * portal/views/wallet.php — the member's wallet: one statement of their money.
 *
 * Draws lib/MemberStatement.php and nothing else. It decides nothing and
 * writes nothing: every line is a row Membership, NgvLedger or OfflinePayments
 * already holds, and those stay the places money is paid and recorded. This
 * page only puts them on one page, so "what do I owe, and what have I paid?"
 * has an answer.
 *
 *   counted       charges and the money that arrived for them
 *   not counted   money the member reported sending that the office has not
 *                 confirmed: shown, so they can see it is known about, and
 *                 left out of the balance until it is confirmed
 *   not all of it a ledger that could not be read is named, and the balance
 *                 says it may be incomplete rather than look smaller than the
 *                 truth
 *
 * Expects $myStatement (MemberStatement::for) from portal/index.php.
 */
declare(strict_types=1);

$wS       = $myStatement;
$wMoney   = static fn(int $k): string => MemberStatement::naira($k);
$wWhere   = ['dues' => 'Membership dues', 'ngv' => 'NextGen Vanguard', 'offline' => 'Reported payment'];
$wMissing = ['dues' => 'your membership dues', 'ngv' => 'your NextGen Vanguard fees', 'offline' => 'payments you reported'];
$wDay     = static function (string $at): string {
    $t = strtotime($at);
    return $t ? date('j M Y', $t) : '';
};
$wBal     = (int) $wS['balance_kobo'];
$wRows    = array_reverse($wS['entries']);   /* newest first: the line just paid is the one looked for */
?>
      <section class="pview avp-view avp-wallet" id="view-wallet" data-view="wallet" hidden aria-labelledby="avpWalletH">
        <div class="avp-view-head"><div class="avp-head-t"><h1 class="avp-h1" id="avpWalletH">Wallet</h1>
          <p class="avp-purpose">What you owe, what you have paid, and where we pay you.</p></div></div>

<?php if (!$wS['complete']): ?>
        <p class="avp-wallet-warn" role="alert">We could not read <?= e(implode(' or ', array_map(static fn($s) => $wMissing[$s] ?? $s, $wS['problems']))) ?> just now, so this is not all of it, and the balance below may be wrong. <?php /* A fresh query each render, so the link always reloads the page rather than only moving the hash. */ ?><a href="/portal/?r=<?= time() ?>#wallet">Try again</a></p>
<?php endif; ?>

<?php /* Where you stand (portal/system.css, .avr-*): the balance is the page's one big number,
   with its one action; what was paid, and what waits to be confirmed, sit under it. */
$wPayAt = in_array('ngv', $wS['sources'], true) ? 'ngv-account' : 'membership';
$wClean = $wS['complete'] && !$wRows && $wBal === 0 && (int) $wS['pending_kobo'] === 0; /* nothing ever charged or paid */
$wIco = static fn(string $d): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>'; ?>
        <section class="avr-box" aria-label="Your money at a glance">
          <div class="avr-hero">
            <div>
              <p class="avr-hero-k"><?= $wBal > 0 ? 'To pay' : ($wBal < 0 ? 'In credit' : 'Your balance') ?></p>
<?php if ($wClean): ?>              <p class="avr-hero-v avr-hero-v--word avr-hero-v--ok">All clear</p>
              <p class="avr-hero-s">You owe nothing. Nothing has been charged to you or paid by you yet.</p>
<?php else: ?>              <p class="avr-hero-v av-num<?= $wBal > 0 ? ' avr-hero-v--owe' : ($wBal < 0 ? ' avr-hero-v--ok' : '') ?>"><?= e($wMoney(abs($wBal))) ?></p>
              <p class="avr-hero-s"><?= $wBal > 0 ? 'You owe this.' : ($wBal < 0 ? 'You have paid this much more than has been charged.' : 'You owe nothing.') ?><?= $wS['complete'] ? '' : ' Possibly incomplete.' ?></p>
<?php endif; ?>
            </div>
<?php if ($wBal > 0): ?>            <a class="avr-pill" href="#<?= $wPayAt ?>" data-goto="<?= $wPayAt ?>">Pay what I owe</a>
<?php endif; ?>
          </div>
        </section>
<?php if (!$wClean): ?>
        <div class="avr-two">
          <section class="avr-box"><p class="avr-hero-k">Paid</p><p class="avr-hero-v av-num"><?= e($wMoney((int) $wS['paid_kobo'])) ?></p><p class="avr-hero-s">Of <?= e($wMoney((int) $wS['charged_kobo'])) ?> charged.</p></section>
<?php if ((int) $wS['pending_kobo'] > 0): ?>
          <section class="avr-box"><p class="avr-hero-k">Waiting to be confirmed</p><p class="avr-hero-v av-num"><?= e($wMoney((int) $wS['pending_kobo'])) ?></p><p class="avr-hero-s">Not counted yet. The office checks the receipt, then it counts.</p></section>
<?php else: ?>
          <section class="avr-box"><p class="avr-hero-k">Charged</p><p class="avr-hero-v av-num"><?= e($wMoney((int) $wS['charged_kobo'])) ?></p><p class="avr-hero-s">Everything ever charged to you.</p></section>
<?php endif; ?>
        </div>
<?php endif; ?>

<?php
/* Turning the wallet on (lib/MemberWallet.php, ADR 0125): where the office pays the member, and how
   the wallet works, said once. It moves no money; a withdrawal is still checked by two people. */
$wAcc = isset($u['id']) ? MemberWallet::of((int) $u['id']) : null;
if ($wAcc !== null): ?>
        <section class="avp-card" id="walletAccount" aria-labelledby="walletAccH" data-csrf="<?= e(function_exists('av_csrf_token') ? av_csrf_token() : '') ?>">
          <div class="avp-card-head"><h2 id="walletAccH">Where we pay you</h2></div>
          <div class="avp-card-body">
<?php if ($wAcc['active']): ?>
            <p class="avp-wallet-intro">Showers, approved bonuses, project pay and support go here.</p>
            <div class="avr-row avr-row--flush"><span class="avr-sq avr-sq--blue"><?= $wIco('M3 21h18M5 21V10M19 21V10M12 3l9 5H3zM9 21v-7M15 21v-7') ?></span><span class="avr-t"><b><?= e($wAcc['bank']) ?> ····<?= e($wAcc['account_last4']) ?></b><small><?= e($wAcc['account_name']) ?></small></span><span class="avr-v">On</span></div>
            <p class="avp-wallet-acts"><button type="button" class="avp-btn" data-wa-edit>Change my account</button> <button type="button" class="avp-btn avp-btn--sq" data-wa-off>Turn my wallet off</button></p>
<?php else: ?>
            <p class="avp-wallet-intro">Turn your wallet on to receive eligible community benefits: birthday and other showers, approved bonuses, project pay and support.</p>
            <details class="avp-create"><summary>Turn on my wallet</summary><div class="avp-create-body">
<?php endif; ?>
            <form class="avp-form" novalidate data-terms="<?= e(MemberWallet::TERMS_VERSION) ?>"<?= $wAcc['active'] ? ' hidden' : '' ?>>
              <label class="avp-form-wide">Bank <input name="bank" maxlength="80" required autocomplete="off"></label>
              <label class="avp-form-wide">Account number <input name="account_no" inputmode="numeric" maxlength="10" required autocomplete="off"></label>
              <label class="avp-form-wide">Name on the account <input name="account_name" maxlength="120" required autocomplete="name"></label>
              <p class="avp-form-wide avp-wallet-how"><?= e(MemberWallet::TERMS) ?></p>
              <label class="avp-form-wide"><span><input type="checkbox" name="agree"> I agree to how the wallet works</span></label>
              <div class="avp-form-wide avp-wallet-acts"><button class="avp-btn avp-btn--ink" type="submit"><?= $wAcc['active'] ? 'Save my account' : 'Activate my wallet' ?></button></div>
            </form>
<?php if (!$wAcc['active']): ?>            </div></details>
<?php endif; ?>
            <p class="avp-wallet-intro" data-wa-msg role="status" aria-live="polite"></p>
          </div>
        </section>
        <script src="<?= e(av_asset('/portal/wallet-account.js')) ?>" defer></script>
<?php endif; ?>

<?php if (!$wClean): ?>
        <section class="avr-box" aria-labelledby="avpWalletListH">
          <div class="avr-bh"><h2 id="avpWalletListH">Statement</h2><p><?= count($wRows) ?> <?= count($wRows) === 1 ? 'entry' : 'entries' ?>, newest first.</p></div>
<?php if (!$wRows): ?>
          <p class="pc-empty avr-bh"><?= $wS['complete'] ? 'Nothing has been charged to you or paid by you yet.' : 'Nothing could be shown. Try again in a minute.' ?></p>
<?php else: ?>
          <ul class="avr-list avp-wallet-list">
<?php foreach ($wRows as $wi => $w):
        $charge = (int) $w['charge_kobo']; $credit = (int) $w['credit_kobo'];
        /* Dues are a standing, not an invoice: charged and paid at once, so
           they are shown as paid and move no balance. */
        $both   = $charge > 0 && $credit > 0;
        if (!empty($w['pending']))  { $amt = $wMoney($credit); $tone = 'avr-amt--mut'; $sr = 'reported, not counted yet'; $sq = ['grey', 'M12 19V5M5 12l7-7 7 7']; }
        elseif ($both)              { $amt = 'Paid ' . $wMoney($credit); $tone = 'avr-amt--in'; $sr = ''; $sq = ['brown', 'M3 5h18v14H3zM9 9.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM14 10h4M14 14h4']; }
        elseif ($credit > 0)        { $amt = '−' . $wMoney($credit); $tone = 'avr-amt--in'; $sr = 'paid'; $sq = ['green', 'M12 5v14M5 12l7 7 7-7']; }
        else                        { $amt = '+' . $wMoney($charge); $tone = 'avr-amt--owe'; $sr = 'charged'; $sq = ['orange', 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6']; }
        $meta = array_filter([$wWhere[(string) $w['source']] ?? '', $wDay((string) $w['at']), (string) $w['method'] !== '' && !str_contains((string) $w['label'], (string) $w['method']) ? (string) $w['method'] : '']);
        if ($wi === 6): ?>
          </ul>
          <details class="avr-all"><summary class="avr-more">See all <?= count($wRows) ?> entries</summary>
          <ul class="avr-list avp-wallet-list">
<?php endif; ?>
            <li class="avp-wallet-row<?= !empty($w['pending']) ? ' is-pending' : '' ?>"><div class="avr-row">
              <span class="avr-sq avr-sq--<?= $sq[0] ?>"><?= $wIco($sq[1]) ?></span>
              <span class="avr-t"><b><?= e((string) $w['label']) ?></b><small><?= e(implode(' · ', $meta)) ?> · <?= !empty($w['pending']) ? 'Not counted yet' : 'Balance ' . e($wMoney((int) $w['balance_kobo'])) ?></small></span>
              <span class="avr-amt <?= e($tone) ?> av-num"><?= e($amt) ?><?php if ($sr !== ''): ?><span class="avp-wallet-sr"> (<?= e($sr) ?>)</span><?php endif; ?></span>
            </div></li>
<?php endforeach; ?>
          </ul>
<?php if (count($wRows) > 6): ?>          </details>
<?php endif; ?>
<?php endif; ?>
<?php if ($wBal > 0): ?>
          <p class="avp-wallet-how avr-foot"><?php if (in_array('ngv', $wS['sources'], true)): ?>Pay NextGen Vanguard fees from <a href="#ngv-account">Fees &amp; account</a>. <?php endif; ?>You can also pay at the office or by transfer, then send the office the receipt or bank alert: it is checked, recorded, and appears here.</p>
<?php endif; ?>
        </section>
<?php endif; ?>

        <?php /* NGG volunteer pay: money NGG owes them, read from NGG when this
                 view opens (portal/wallet.js → portal/ngg-pay.php → lib/NggPay.php).
                 Shown beside the statement, never added to its balance. Hidden
                 for anybody who is not an NGG volunteer. */ ?>
        <section class="avp-card avp-wallet-ngg" id="walletNgg" aria-labelledby="avpWalletNggH" data-csrf="<?= e(av_csrf_token()) ?>" hidden>
          <div class="avp-card-head"><h2 id="avpWalletNggH">NGG volunteer pay</h2><span class="avp-wallet-count" id="walletNggSub"></span></div>
          <div class="avp-card-body">
            <p class="avp-wallet-intro" id="walletNggMsg" role="status" aria-live="polite">Loading your NGG volunteer pay…</p>
            <div class="avp-kpis" id="walletNggKpis" hidden>
              <div class="avp-kpi"><div class="avp-kpi-top"><span class="avp-kpi-l">Owed to you</span></div><div class="avp-kpi-v av-num" id="walletNggOwed"></div><div class="avp-kpi-s">By NGG, for days not yet paid. Not part of your Afrovanguard balance.</div></div>
              <div class="avp-kpi"><div class="avp-kpi-top"><span class="avp-kpi-l">Earned</span></div><div class="avp-kpi-v av-num" id="walletNggEarned"></div><div class="avp-kpi-s" id="walletNggDays"></div></div>
              <div class="avp-kpi"><div class="avp-kpi-top"><span class="avp-kpi-l">Paid to you</span></div><div class="avp-kpi-v av-num" id="walletNggPaid"></div><div class="avp-kpi-s" id="walletNggLast"></div></div>
            </div>
            <p class="avp-wallet-intro" id="walletNggFines" hidden></p>
            <?php /* Where NGG pays them: shown as the bank and the last four digits.
                     The number is typed here and sent to NGG, never shown back;
                     NGG emails the volunteer about every change. */ ?>
            <div class="avp-wallet-bank" id="walletNggBank" hidden>
              <h3 class="avp-wallet-h3">Where NGG pays you</h3>
              <p class="avp-wallet-intro" id="walletNggBankNow"></p>
              <button type="button" class="avp-btn" id="walletNggBankOpen" aria-expanded="false" aria-controls="walletNggBankForm">Add bank details</button>
              <form class="avp-form" id="walletNggBankForm" hidden novalidate>
                <label class="avp-form-wide">Bank <input name="bankName" maxlength="80" required autocomplete="off"></label>
                <label class="avp-form-wide">Account number <input name="accountNumber" inputmode="numeric" maxlength="13" required autocomplete="off"></label>
                <label class="avp-form-wide">Name on the account <input name="accountName" maxlength="120" required autocomplete="name"></label>
                <p class="avp-wallet-bad avp-form-wide" id="walletNggBankBad" role="alert" hidden></p>
                <div class="avp-form-wide avp-wallet-acts"><button class="avp-btn avp-btn--ink" type="submit">Save</button> <button class="avp-btn" type="button" id="walletNggBankCancel">Cancel</button></div>
              </form>
              <p class="avp-wallet-intro" id="walletNggBankDone" role="status" aria-live="polite"></p>
            </div>
            <h3 class="avp-wallet-h3" id="walletNggPaysH" hidden>Payments</h3>
            <ul class="avp-wallet-list" id="walletNggPays" aria-labelledby="walletNggPaysH" hidden></ul>
            <h3 class="avp-wallet-h3" id="walletNggDaysH" hidden>Days</h3>
            <ul class="avp-wallet-list" id="walletNggList" aria-label="Your NGG volunteer days" hidden></ul>
            <button type="button" class="avp-btn" id="walletNggRetry" hidden>Try again</button>
          </div>
        </section>
<?php
/* Birthday gift money (lib/BirthdayGifts.php, ADR 0093): what people gave on the member's birthday,
   and withdrawing it to a bank account. Staff pay it out; two people, one approves and another pays. */
$wgUid = (int) ($u['id'] ?? 0);
$wgBal = $wgUid && class_exists('BirthdayGifts') ? BirthdayGifts::balance($wgUid) : 0;
$wgIn = $wgUid && class_exists('BirthdayGifts') ? BirthdayGifts::received($wgUid, 20) : [];
$wgOut = $wgUid && class_exists('BirthdayGifts') ? BirthdayGifts::withdrawals($wgUid) : [];
$wgWord = ['requested' => 'Asked', 'approved' => 'Approved, being paid', 'paid' => 'Paid', 'rejected' => 'Not paid', 'cancelled' => 'Cancelled'];
$wgOpen = (bool) array_filter($wgOut, static fn($w) => in_array($w['status'], ['requested', 'approved'], true));
if ($wgIn || $wgOut): ?>
        <section class="avp-card avp-wallet-gifts" id="walletGifts" aria-labelledby="walletGiftsH" data-csrf="<?= e(function_exists('av_csrf_token') ? av_csrf_token() : '') ?>">
          <div class="avp-card-head"><h2 id="walletGiftsH">Birthday gifts</h2><span class="avp-chip avp-chip--green" id="walletGiftBal"><?= e(BirthdayGifts::naira($wgBal)) ?></span></div>
          <div class="avp-card-body">
            <p class="avp-wallet-intro">Money people gave you on your birthday. It is yours: withdraw it to your bank account whenever you like. The office pays it, usually within a few working days.</p>
<?php if ($wgBal >= BirthdayGifts::MIN_WITHDRAW * 100 && !$wgOpen): ?>
            <form class="avp-form" id="walletGiftOut" novalidate>
              <label class="avp-form-wide">Amount in naira <input name="naira" type="number" min="<?= BirthdayGifts::MIN_WITHDRAW ?>" max="<?= intdiv($wgBal, 100) ?>" step="1" value="<?= intdiv($wgBal, 100) ?>" required></label>
<?php $wgAcc = isset($u['id']) ? MemberWallet::accountFor((int) $u['id']) : null; ?>
              <label class="avp-form-wide">Bank <input name="bank" maxlength="80" required autocomplete="off" value="<?= e((string) ($wgAcc['bank'] ?? '')) ?>"></label>
              <label class="avp-form-wide">Account number <input name="account_no" inputmode="numeric" maxlength="10" required autocomplete="off" value="<?= e((string) ($wgAcc['account_no'] ?? '')) ?>"></label>
              <label class="avp-form-wide">Name on the account <input name="account_name" maxlength="120" required autocomplete="name" value="<?= e((string) ($wgAcc['account_name'] ?? '')) ?>"></label>
              <p class="avp-wallet-bad avp-form-wide" role="alert" hidden></p>
              <div class="avp-form-wide avp-wallet-acts"><button class="avp-btn avp-btn--ink" type="submit">Withdraw my gift money</button></div>
            </form>
<?php elseif ($wgBal > 0 && !$wgOpen): ?>
            <p class="avp-wallet-how">You can withdraw from ₦<?= BirthdayGifts::MIN_WITHDRAW ?>.</p>
<?php endif; ?>
<?php if ($wgOut): ?>
            <h3 class="avp-wallet-h3">Withdrawals</h3>
            <ul class="avp-wallet-list">
<?php foreach ($wgOut as $w): ?>              <li class="avp-wallet-row"><span class="avp-wallet-what"><b><?= e($wgWord[$w['status']] ?? $w['status']) ?></b><span><?= e($w['bank']) ?> ····<?= e($w['account_last4']) ?> · <?= e($wDay($w['at'])) ?><?= $w['reason'] !== '' ? ' · ' . e($w['reason']) : '' ?></span></span>
                <span class="avp-wallet-amts"><span class="avp-wallet-amt"><?= e(BirthdayGifts::naira($w['amount_kobo'])) ?></span><?php if ($w['status'] === 'requested'): ?><button type="button" class="avp-btn avp-btn--sq" data-gift-cancel="<?= (int) $w['id'] ?>">Cancel the request</button><?php endif; ?></span></li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
<?php if ($wgIn): ?>
            <h3 class="avp-wallet-h3">Gifts</h3>
            <ul class="avp-wallet-list">
<?php foreach ($wgIn as $g): ?>              <li class="avp-wallet-row"><span class="avp-wallet-what"><b>From <?= e($g['from']) ?></b><span><?= e($wDay($g['at'])) ?><?= $g['note'] !== '' ? ' · ' . e($g['note']) : '' ?></span></span><span class="avp-wallet-amts"><span class="avp-wallet-amt is-green"><?= e(BirthdayGifts::naira($g['amount_kobo'])) ?></span></span></li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
            <p class="avp-wallet-intro" id="walletGiftMsg" role="status" aria-live="polite"></p>
          </div>
        </section>
        <script src="<?= e(av_asset('/portal/wallet-gifts.js')) ?>" defer></script>
<?php endif; ?>
      </section>
