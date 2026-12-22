<?php
/**
 * portal/_coi-welcome.php — welcome to the Circle of Influence (lib/CoiCharter.php, ADR 0098).
 *
 * Three short pages: why a circle (the ten reasons in three themes, each with
 * how the circle makes it real and a link to it), alone or within a circle,
 * and the principle, ending in the member's commitment. It opens by itself
 * for a member who has joined or asked to join a circle and has not committed
 * yet (CoiCharter::needsWelcome), and from any [data-coi-welcome] link or
 * #coi-welcome at any time. Behaviour: portal/coi-welcome.js.
 *
 * Without the script every page is shown, one after another, and the
 * commitment is still a button; nothing is hidden by the stylesheet.
 *
 * Expects $u (the signed-in member).
 */
if (!isset($u['id']) || !class_exists('CoiCharter')) return;
$cwUid = (int) $u['id'];
$cwAt = CoiCharter::acceptedAt($cwUid);
$cwAuto = CoiCharter::needsWelcome($cwUid);
$cwFirst = trim(explode(' ', trim((string) ($u['name'] ?? '')))[0] ?? '');
$cwDate = $cwAt ? date('j F Y', strtotime($cwAt . ' UTC') ?: time()) : '';
$cwLives = CoiCharter::lives();
?>
<dialog class="cw" id="coiWelcome" aria-labelledby="cwH1" data-csrf="<?= e(av_csrf_token()) ?>"<?= $cwAuto ? ' data-auto' : '' ?>>
  <div class="cw-sheet">
    <header class="cw-top">
      <p class="cw-k">Afrovanguard COI · Circle of Influence</p>
      <button type="button" class="cw-x" data-cw-close aria-label="Close the welcome">×</button>
      <ol class="cw-dots" aria-hidden="true"><li class="on"></li><li></li><li></li></ol>
    </header>

    <section class="cw-page" data-cw-page="1" aria-labelledby="cwH1">
      <h2 class="cw-h" id="cwH1"><?= $cwAt ? 'Why your circle exists' : 'Welcome to your circle' . ($cwFirst !== '' ? ', ' . e($cwFirst) : '') ?></h2>
      <p class="cw-lead"><?= e(CoiCharter::OPENING) ?></p>
      <p class="cw-p">A circle is <?= (int) $cwLives ?> lives: a Lead and up to <?= (int) ($cwLives - 1) ?> Vanguards at your level, meeting every week to grow, hold one another to account and multiply their influence. Here is what it gives you, and how.</p>
<?php foreach (CoiCharter::THEMES as $tk => [$tName, $tLine, $reasons]): ?>
      <div class="cw-theme cw-theme--<?= e($tk) ?>">
        <h3 class="cw-th"><span><?= e($tName) ?></span> <?= e($tLine) ?></h3>
        <ul class="cw-reasons">
<?php foreach ($reasons as [$rTitle, $rQuote, $rWhat, $rHow, $rHref]): ?>
          <li>
            <b><?= e($rTitle) ?></b>
            <q><?= e($rQuote) ?></q>
            <span class="cw-what"><?= e($rWhat) ?></span>
            <a class="cw-how" href="<?= e($rHref) ?>" data-cw-go><?= e($rHow) ?></a>
          </li>
<?php endforeach; ?>
        </ul>
      </div>
<?php endforeach; ?>
    </section>

    <section class="cw-page" data-cw-page="2" aria-labelledby="cwH2">
      <h2 class="cw-h" id="cwH2">Alone, and within a circle</h2>
      <p class="cw-p">What changes when you stop working alone.</p>
      <table class="cw-vs">
        <thead><tr><th scope="col">Alone</th><th scope="col">Within a functional circle</th></tr></thead>
        <tbody>
<?php foreach (CoiCharter::COMPARE as [$alone, $within]): ?>
          <tr><td><?= e($alone) ?></td><td><?= e($within) ?></td></tr>
<?php endforeach; ?>
        </tbody>
      </table>
    </section>

    <section class="cw-page" data-cw-page="3" aria-labelledby="cwH3">
      <h2 class="cw-h" id="cwH3">The principle</h2>
      <p class="cw-p"><?= e(CoiCharter::NOT_THIS) ?></p>
      <p class="cw-lead"><?= e(CoiCharter::IS_THIS) ?></p>
      <p class="cw-p">Being in a circle guarantees none of these benefits. They are earned, and trust is shown, never presumed. Each of us commits to:</p>
      <ol class="cw-earn">
<?php foreach (CoiCharter::EARNED_BY as [$eName, $eMeans]): ?>
        <li><b><?= e($eName) ?></b> <span><?= e($eMeans) ?></span></li>
<?php endforeach; ?>
      </ol>
      <ul class="cw-come">
<?php foreach (CoiCharter::COME_WITH as $line): ?>
        <li><?= e($line) ?></li>
<?php endforeach; ?>
      </ul>
      <div class="cw-commit">
<?php if ($cwAt): ?>
        <p class="cw-done" role="status">You committed to your circle on <?= e($cwDate) ?>.</p>
<?php else: ?>
        <button type="button" class="cw-btn cw-btn--gold" data-cw-accept>I commit to my circle</button>
        <p class="cw-msg" role="status" aria-live="polite"></p>
<?php endif; ?>
      </div>
      <footer class="cw-sign">
        <p class="cw-motto"><?= e(CoiCharter::MOTTO) ?></p>
        <p><?= e(CoiCharter::CREED) ?></p>
        <p class="cw-org"><?= e(CoiCharter::SIGN) ?></p>
      </footer>
    </section>

    <nav class="cw-nav" aria-label="Welcome pages" hidden>
      <button type="button" class="cw-btn cw-btn--line" data-cw-back>Back</button>
      <span class="cw-step" aria-live="polite">1 of 3</span>
      <button type="button" class="cw-btn" data-cw-next>Next</button>
    </nav>
  </div>
</dialog>
