<?php
/**
 * portal/views/cycles.php — My cycles: the Cycles of Influence a member belongs to,
 * is invited to, or can join (lib/Cycles.php, ADR 0063).
 *
 * A cycle is formed around an area of growth; joining is the member's choice, and
 * their goals are never shown to the cycle. Hook: #cyclesApp (portal/cycles.js).
 */
declare(strict_types=1);
?>
      <section class="pview avp-view avp-cycles" id="view-cycles" data-view="cycles" hidden aria-labelledby="avpCycH">
        <div class="avp-view-head"><h1 class="avp-h1" id="avpCycH">My cycles</h1></div>
        <p class="avp-req-intro">Cycles of Influence are small communities of members growing in the same direction: they meet, learn, take on assignments and keep one another going. Your goals stay yours; the cycle sees only that you joined.</p>
        <div class="avp-stack" id="cyclesApp" data-csrf="<?= e(av_csrf_token()) ?>">
          <p class="pcard-note" data-cy-msg role="status" aria-live="polite" hidden></p>
          <section class="avp-card" aria-labelledby="cyMineH">
            <div class="pcard-head"><h2 id="cyMineH">My cycles and invitations</h2></div>
            <div class="pcard-body"><div data-cy-mine aria-live="polite"><p class="pcard-note">Loading…</p></div></div>
          </section>
          <section class="avp-card" aria-labelledby="cyOpenH">
            <div class="pcard-head"><h2 id="cyOpenH">Cycles you can join</h2></div>
            <div class="pcard-body"><div data-cy-open aria-live="polite"></div></div>
          </section>
          <section class="avp-card" aria-labelledby="cyPastH" data-cy-pastwrap hidden>
            <div class="pcard-head"><h2 id="cyPastH">Cycles I was part of</h2></div>
            <div class="pcard-body"><div data-cy-past></div></div>
          </section>
        </div>
      </section>
