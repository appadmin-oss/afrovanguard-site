<?php
/**
 * portal/_year-letter.php — the year-end letter on Today (lib/YearLetter.php, ADR 0097).
 *
 * Drawn by portal/views/today.php, which defines $u, $first, $todayKey and
 * $isOrg. Outside the season it draws nothing. Inside it draws:
 *   - a quiet line, "A letter for you", that opens it at any time;
 *   - the letter itself, a <dialog> that opens by itself the first time in the
 *     season (data-auto), except on the member's birthday, which has its own
 *     pop-up that day.
 * The gift card's button opens the Vanguard Pulse card (portal/_pulse-card.php).
 */
declare(strict_types=1);

$ylYear = class_exists('YearLetter') ? YearLetter::yearFor((string) $todayKey) : null;
if ($ylYear !== null):
    $ylUid  = (int) ($u['id'] ?? 0);
    $ylSeen = YearLetter::seen($ylUid, $ylYear);
    $yl     = YearLetter::compose((string) ($first ?? ''), YearLetter::facts($ylUid, $ylYear), $ylYear);
    $ylBday = false;
    try { $ylBday = class_exists('BirthdayGifts') && BirthdayGifts::mine($ylUid) !== null; } catch (Throwable $e) {}
    $ylAuto = !$ylSeen && !$ylBday;
?>
        <p class="yl-open-line"><button type="button" class="yl-open" data-yl-open aria-haspopup="dialog"><span class="yl-open-seal" aria-hidden="true"></span>A letter for you<?= $ylSeen ? '' : ' <span class="yl-new">New</span>' ?></button></p>
        <dialog class="yl-dlg" id="ylLetter" aria-labelledby="ylGreet" data-csrf="<?= e(av_csrf_token()) ?>"<?= $ylAuto ? ' data-auto' : '' ?>>
          <div class="yl-stage">
            <aside class="yl-gift" aria-labelledby="ylGiftH">
              <p class="yl-gift-k">A gift for your year</p>
              <h2 class="yl-gift-h" id="ylGiftH">Your <?= (int) $yl['year'] ?>, in numbers</h2>
<?php if ($yl['stats']): ?>
              <dl class="yl-gift-stats">
<?php foreach ($yl['stats'] as $st): ?>                <div><dt><?= e($st['label']) ?></dt><dd><?= e($st['n']) ?></dd></div>
<?php endforeach; ?>
              </dl>
<?php else: ?>
              <p class="yl-gift-none">Your record for <?= (int) ($yl['year'] + 1) ?> starts on 1 January. We will count every step.</p>
<?php endif; ?>
              <div class="yl-gift-ft">
                <button type="button" class="yl-gift-btn" data-hv-pulse aria-haspopup="dialog">Share my year</button>
                <span>Your Vanguard Pulse card. You see it before anyone else does.</span>
              </div>
            </aside>
            <article class="yl-paper">
              <div class="yl-band" aria-hidden="true"></div>
              <img class="yl-seal" src="/assets/site/av-seal-96.png" alt="" width="56" height="56">
              <p class="yl-date"><?= e(date('j F Y', strtotime((string) $todayKey) ?: time())) ?></p>
              <h2 class="yl-greet" id="ylGreet"><?= e($yl['greeting']) ?></h2>
<?php foreach ($yl['paras'] as $p): ?>              <p class="yl-p"><?= e($p) ?></p>
<?php endforeach; ?>
              <p class="yl-sign">With gratitude,<br><span><?= e($yl['signed']) ?></span></p>
              <div class="yl-acts">
<?php if (!empty($isOrg)): ?>                <a class="yl-btn yl-btn--ink" href="#growth" data-goto="growth" data-yl-close>Write my goal for <?= (int) ($yl['year'] + 1) ?></a>
<?php else: ?>                <a class="yl-btn yl-btn--ink" href="#quest" data-goto="quest" data-yl-close>See my Quest</a>
<?php endif; ?>
                <button type="button" class="yl-btn" data-yl-close autofocus>Close the letter</button>
              </div>
            </article>
          </div>
        </dialog>
<?php endif; ?>
