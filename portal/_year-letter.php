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
 * The opening (portal/yearletter.js): an envelope arrives, its seal breaks,
 * the flap opens and this letter slides out of it. Script only, so the letter
 * is never hidden if motion fails.
 * The gift card's button turns the letter over to the member's Afrovanguard
 * year card (portal/wrapped-card.php): share it to WhatsApp, or download it.
 */
declare(strict_types=1);

$ylYear = class_exists('YearLetter') ? YearLetter::yearFor((string) $todayKey) : null;
if ($ylYear !== null):
    $ylUid  = (int) ($u['id'] ?? 0);
    $ylSeen = YearLetter::seen($ylUid, $ylYear);
    $ylFacts = YearLetter::facts($ylUid, $ylYear);
    $yl     = YearLetter::compose((string) ($first ?? ''), $ylFacts, $ylYear, YearLetter::together($ylYear));
    $ylCard = '/portal/wrapped-card.php?v=' . substr(md5(json_encode($yl['stats']) . $yl['word'] . (class_exists('BirthdayGifts') ? BirthdayGifts::photoUrl($ylUid) : '')), 0, 10);
    $ylCap  = YearWrapped::caption($ylFacts, $ylYear, $yl['word']);
    $ylBday = false;
    try { $ylBday = class_exists('BirthdayGifts') && BirthdayGifts::mine($ylUid) !== null; } catch (Throwable $e) {}
    $ylAuto = !$ylSeen && !$ylBday;
?>
        <div class="yl-card">
          <img class="yl-card-seal" src="/assets/site/av-seal-96.png" alt="" width="56" height="56">
          <p class="yl-card-k">From Afrovanguard<?= $ylSeen ? '' : ' <span class="yl-new">New</span>' ?></p>
          <h3 class="yl-card-h">A letter for you<?= ($first ?? '') !== '' ? ', ' . e((string) $first) : '' ?></h3>
          <p class="yl-card-s">Your <?= (int) $yl['year'] ?> with us, in a few lines, and your year on one card to share.</p>
          <button type="button" class="yl-open" data-yl-open aria-haspopup="dialog"><?= $ylSeen ? 'Read my letter again' : 'Open my letter' ?></button>
        </div>
        <dialog class="yl-dlg" id="ylLetter" aria-labelledby="ylGreet" data-csrf="<?= e(av_csrf_token()) ?>" data-card="<?= e($ylCard) ?>" data-caption="<?= e($ylCap) ?>" data-year="<?= (int) $yl['year'] ?>"<?= $ylAuto ? ' data-auto' : '' ?>>
          <div class="yl-stage">
            <div class="yl-env-back" aria-hidden="true" hidden></div>
            <div class="yl-env-front" aria-hidden="true" hidden><svg viewBox="0 0 100 62" preserveAspectRatio="none" focusable="false">
              <defs><linearGradient id="ylEnvF" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#21452F"/><stop offset="1" stop-color="#132C1E"/></linearGradient></defs>
              <path d="M0 0 L50 29 L100 0 L100 62 L0 62 Z" fill="url(#ylEnvF)"/>
              <path d="M0 62 L43 33 M100 62 L57 33" stroke="#0B1D14" stroke-opacity=".55" fill="none" vector-effect="non-scaling-stroke" stroke-width="1.5"/>
              <path d="M0 0 L50 29 L100 0" stroke="#E0B54A" stroke-opacity=".75" fill="none" vector-effect="non-scaling-stroke" stroke-width="1.5"/>
            </svg></div>
            <div class="yl-env-flap" aria-hidden="true" hidden><svg viewBox="0 0 100 56" preserveAspectRatio="none" focusable="false">
              <defs><linearGradient id="ylEnvL" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#2A5440"/><stop offset="1" stop-color="#1C3B2B"/></linearGradient></defs>
              <path d="M0 0 L100 0 L50 56 Z" fill="url(#ylEnvL)"/>
              <path d="M0 0 L50 56 L100 0" stroke="#E0B54A" stroke-opacity=".85" fill="none" vector-effect="non-scaling-stroke" stroke-width="1.5"/>
            </svg></div>
            <img class="yl-env-seal" src="/assets/site/av-seal-96.png" alt="" width="60" height="60" aria-hidden="true" hidden>
            <aside class="yl-gift" aria-labelledby="ylGiftH">
              <div class="yl-gift-top">
                <p class="yl-gift-k" id="ylGiftH">Your <?= (int) $yl['year'] ?> in numbers</p>
                <button type="button" class="yl-gift-btn" data-yl-wrap>Share my year</button>
              </div>
<?php if ($yl['stats']): ?>
              <dl class="yl-gift-stats">
<?php if ($yl['word'] !== ''): ?>                <div><dt>your word</dt><dd class="yl-word-dd"><?= e($yl['word']) ?></dd></div>
<?php endif; ?><?php foreach (array_slice($yl['stats'], 0, $yl['word'] !== '' ? 2 : 3) as $st): ?>                <div><dt><?= e($st['label']) ?></dt><dd><?= e($st['n']) ?></dd></div>
<?php endforeach; ?>
              </dl>
<?php else: ?>
              <p class="yl-gift-none">Your first chapter. Your year card still tells what we all did together.</p>
<?php endif; ?>
            </aside>
            <article class="yl-paper" tabindex="-1" autofocus>
              <button type="button" class="yl-x" data-yl-close aria-label="Close the letter">×</button>
              <h2 class="yl-greet" id="ylGreet"><?= e($yl['greeting']) ?></h2>
<?php foreach ($yl['paras'] as $p): ?>              <p class="yl-p"><?= e($p) ?></p>
<?php endforeach; ?>
              <div class="yl-sign">
                <span class="yl-seal-wrap" aria-hidden="true"><span class="yl-ripple"></span><img class="yl-seal" src="/assets/site/av-seal-96.png" alt="" width="44" height="44"></span>
                <p>With gratitude,<br><strong><?= e($yl['signed']) ?></strong></p>
              </div>
              <div class="yl-acts">
<?php if (!empty($isOrg)): ?>                <a class="yl-btn" href="#growth" data-goto="growth" data-yl-close>Write my goal for <?= (int) ($yl['year'] + 1) ?></a>
<?php else: ?>                <a class="yl-btn" href="#quest" data-goto="quest" data-yl-close>See my Quest</a>
<?php endif; ?>
                <button type="button" class="yl-link" data-yl-close>Close the letter</button>
              </div>
            </article>
            <section class="yl-wrap" aria-labelledby="ylWrapH" hidden>
              <h2 class="yl-wrap-h" id="ylWrapH" tabindex="-1">Your year, on one card</h2>
              <p class="yl-wrap-sub">Sized for your WhatsApp Status. Only your first name, photo, word and numbers are on it. Your goals stay private.</p>
              <img class="yl-wrap-img" alt="My <?= (int) $yl['year'] ?> with Afrovanguard: your year card" width="270" height="480">
              <div class="yl-wrap-acts">
                <button type="button" class="yl-btn" data-yl-share>Share on WhatsApp</button>
                <a class="yl-btn yl-btn--ghost" href="<?= e($ylCard) ?>&amp;dl=1" download="my-<?= (int) $yl['year'] ?>-with-afrovanguard.png">Download my card</a>
                <button type="button" class="yl-link" data-yl-back>Back to the letter</button>
              </div>
              <p class="yl-wrap-msg" role="status" aria-live="polite"></p>
            </section>
          </div>
        </dialog>
<?php endif; ?>
