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
 * The opening (portal/yearletter.js): an envelope, its seal, the letter rising
 * out of it. Script only, so the letter is never hidden if motion fails.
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
        <p class="yl-open-line"><button type="button" class="yl-open" data-yl-open aria-haspopup="dialog"><span class="yl-open-seal" aria-hidden="true"></span>A letter for you<?= $ylSeen ? '' : ' <span class="yl-new">New</span>' ?></button></p>
        <dialog class="yl-dlg" id="ylLetter" aria-labelledby="ylGreet" data-csrf="<?= e(av_csrf_token()) ?>" data-card="<?= e($ylCard) ?>" data-caption="<?= e($ylCap) ?>" data-year="<?= (int) $yl['year'] ?>"<?= $ylAuto ? ' data-auto' : '' ?>>
          <div class="yl-stage">
            <div class="yl-env" aria-hidden="true" hidden>
              <div class="yl-env-back"></div><div class="yl-env-flap"></div><div class="yl-env-letter"><i></i><i></i><i></i></div><div class="yl-env-front"></div>
              <img class="yl-env-seal" src="/assets/site/av-seal-96.png" alt="" width="64" height="64">
            </div>
            <canvas class="yl-sparks" aria-hidden="true" hidden></canvas>
            <p class="yl-skip" aria-hidden="true" hidden>Tap to open it now</p>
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
                <img class="yl-seal" src="/assets/site/av-seal-96.png" alt="" width="44" height="44">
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
