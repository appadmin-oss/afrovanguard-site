<?php
/**
 * portal/views/cycles.php — Your cycles: the Cycles of Influence a member belongs to,
 * is invited to, or can join (lib/Cycles.php, ADR 0063). Drawn inside the Circle of
 * Influence page (portal/views/mentorship.php), not as a view of its own: a cycle is
 * the wider community a circle sits in, and two menu entries a word apart ("Circle"
 * and "Cycles" of Influence) sent members back and forth. #cycles still opens here
 * (portal/avp.js SUB).
 *
 * Joining is the member's choice, and their goals are never shown to the cycle.
 * Hook: #cyclesApp (portal/cycles.js).
 */
declare(strict_types=1);
?>
          <section class="pcard coi-cycles" id="coiCycles" aria-labelledby="avpCycH">
            <div class="pcard-head"><h2 id="avpCycH">Your cycles</h2></div>
            <div class="pcard-body">
              <p class="coi-d">A cycle is the wider community for one area of growth, such as technology or enterprise. Its circles are the small weekly groups inside it. Join a cycle, then ask to join one of its circles. Your goals stay yours: the cycle sees only that you joined.</p>
              <div class="coi-cy" id="cyclesApp" data-csrf="<?= e(av_csrf_token()) ?>">
                <p class="pcard-note" data-cy-msg role="status" aria-live="polite" hidden></p>
                <h3 class="coi-h3" id="cyMineH">My cycles and invitations</h3>
                <div data-cy-mine aria-live="polite"><p class="pcard-note">Loading…</p></div>
                <h3 class="coi-h3" id="cyOpenH">Cycles you can join</h3>
                <div data-cy-open aria-live="polite"></div>
                <div data-cy-pastwrap hidden>
                  <h3 class="coi-h3" id="cyPastH">Cycles I was part of</h3>
                  <div data-cy-past></div>
                </div>
              </div>
            </div>
          </section>
