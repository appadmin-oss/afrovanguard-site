<?php
/* portal/views/ngvyear.php — a vanguard's year, and what is worth celebrating.
   The programme clock (NgvClock), today's celebration, milestones reached and
   the ones ahead with the day each is expected (Milestones), their leave and
   allowance, and the cohort's wall. Rendered inside the shell, which defines
   $u, $ngvVars and $collabCsrf. */
$nyUid = (int) $u['id'];
$nyP = NgvMember::participant($nyUid);
if ($nyP && class_exists('Milestones')) { try { Milestones::catchUp($nyUid); } catch (Throwable $e) { error_log('[portal] milestones: ' . $e->getMessage()); } }
$nyToday = $nyP && class_exists('Milestones') ? Milestones::today($nyUid) : [];
$nyReached = class_exists('Milestones') ? Milestones::reached($nyUid) : [];
$nyAhead = $nyP && class_exists('Milestones') ? array_slice(Milestones::ahead($nyP), 0, 4) : [];
$nyWall = class_exists('Milestones') ? Milestones::wall(7) : [];
$nyShare = class_exists('Prefs') && Prefs::get($nyUid, Milestones::PREF_BIRTHDAY, '') === '1';
$nyBday = class_exists('Birthdays') ? Birthdays::of($nyUid) : null;
$nyLeaves = class_exists('GateAttendance') ? array_slice(GateAttendance::excusesFor($nyUid), 0, 6) : [];
$nyDate = static fn(string $d): string => $d === '' ? '' : date('j M Y', (int) strtotime($d . ' 12:00:00'));
?>
        <section class="pview" id="view-ngv-year" data-view="ngv-year" hidden>
          <style>
            .ny-cel{position:relative;overflow:hidden;border-radius:14px;padding:18px 20px;margin:0 0 16px;background:linear-gradient(135deg,#fff7e0,#fde7ef);color:#3a2a10}
            .ny-cel h2{margin:0 0 4px;font-size:1.25rem}.ny-cel p{margin:0}
            .ny-cel i{position:absolute;top:-12px;width:8px;height:14px;border-radius:2px;opacity:.85;animation:nyfall 3.2s linear infinite}
            @keyframes nyfall{to{transform:translateY(160px) rotate(360deg)}}
            @media (prefers-reduced-motion: reduce){.ny-cel i{display:none}}
            .ny-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px}
            .ny-list{list-style:none;margin:0;padding:0}.ny-list li{display:flex;gap:10px;align-items:baseline;padding:7px 0;border-bottom:1px solid rgba(127,127,127,.15)}
            .ny-list li:last-child{border-bottom:0}.ny-e{font-size:1.15rem;width:1.6em;text-align:center}.ny-d{margin-left:auto;font-size:12.5px;opacity:.75;white-space:nowrap}
            .ny-soon{opacity:.7}
          </style>
          <div class="view-head">
            <div><h1>My year &amp; celebrations</h1><p class="view-sub">How far you are through your twelve months on the programme, the days worth celebrating, and your leave.</p></div>
          </div>
<?php if ($nyToday): $c0 = $nyToday[0]; ?>
          <div class="ny-cel" role="status">
            <?php foreach (['#f3b416', '#e0457b', '#2a9d8f', '#7c3aed', '#f3b416', '#e0457b', '#2a9d8f', '#7c3aed', '#f59e0b', '#16a34a'] as $ci => $cc): ?><i aria-hidden="true" style="left:<?= 6 + $ci * 9 ?>%;background:<?= $cc ?>;animation-delay:<?= round($ci * 0.31, 2) ?>s"></i><?php endforeach; ?>
            <h2><?= e($c0['emoji'] . ' ' . $c0['label']) ?><?= $c0['key'] === 'birthday' ? ', ' . e(trim(explode(' ', trim((string) $u['name']))[0])) : '' ?>!</h2>
            <p><?= e($c0['line']) ?><?php if (count($nyToday) > 1): ?> Also: <?= e(implode(', ', array_map(static fn($x) => $x['emoji'] . ' ' . $x['label'], array_slice($nyToday, 1)))) ?>.<?php endif; ?></p>
          </div>
<?php endif; ?>
          <div class="ny-grid">
            <section class="pcard">
              <div class="pcard-head"><h2>Your programme year</h2></div>
              <div class="pcard-body">
<?php if ($nyP) { $clk = NgvMember::programmeWindow($nyP); $clkFor = 'self'; $clkAllowance = class_exists('NgvClock') ? NgvClock::allowanceLeft($nyP) : []; include AV_ROOT . '/academy/ngv/_programme-clock.php'; } ?>
<?php if (!$nyP || (string) ($nyP['start_date'] ?? '') === ''): ?>                <p class="pcard-note">Your programme year starts the day you finish registering at the CACENTRE.</p>
<?php endif; ?>
              </div>
            </section>

            <section class="pcard">
              <div class="pcard-head"><h2>Milestones</h2></div>
              <div class="pcard-body">
                <ul class="ny-list">
<?php foreach (array_reverse($nyReached, true) as $mk => $on): [$ml, $me] = Milestones::label($mk); ?>
                  <li><span class="ny-e" aria-hidden="true"><?= e($me) ?></span><span><?= e($ml) ?></span><span class="ny-d"><?= e($nyDate($on)) ?></span></li>
<?php endforeach; ?>
<?php foreach ($nyAhead as $a): ?>
                  <li class="ny-soon"><span class="ny-e" aria-hidden="true"><?= e($a['emoji']) ?></span><span><?= e($a['label']) ?></span><span class="ny-d">around <?= e($nyDate($a['expected'])) ?></span></li>
<?php endforeach; ?>
<?php if (!$nyReached && !$nyAhead): ?>                  <li><span>Your first milestone is day one.</span></li>
<?php endif; ?>
                </ul>
                <p class="pcard-note">Programme milestones count days ON the programme: time suspended or away without word does not bring them sooner.</p>
              </div>
            </section>

            <section class="pcard">
              <div class="pcard-head"><h2>Leave</h2></div>
              <div class="pcard-body">
<?php if ($nyLeaves): ?>
                <ul class="ny-list">
<?php foreach ($nyLeaves as $lv): $ls = (string) $lv['status']; ?>
                  <li><span><?= e(GateAttendance::leaveLabel($lv)) ?><?= (int) $lv['days'] > 1 ? ' · ' . e(NgvClock::LEAVE_KINDS[NgvClock::kindOf($lv)]['label']) : '' ?></span>
                      <span class="ny-d"><span class="pchip pchip--<?= $ls === 'approved' ? 'green' : ($ls === 'declined' ? 'red' : 'gold') ?>"><?= e(['pending' => 'Waiting', 'approved' => 'Approved', 'declined' => 'Declined'][$ls] ?? $ls) ?></span><?= (string) ($lv['terms'] ?? '') !== '' ? ' ' . e(NgvClock::TERMS[(string) $lv['terms']] ?? '') : '' ?></span></li>
<?php endforeach; ?>
                </ul>
<?php else: ?>                <p class="pcard-note">No leave asked for yet.</p>
<?php endif; ?>
                <p><a class="pbtn pbtn-gold" href="#attendance" data-goto="attendance">Ask for leave</a></p>
                <p class="pcard-note">Academic leave covers exams and school terms: up to 120 days, asked for up to six months ahead.</p>
              </div>
            </section>

<?php if ($nyP && class_exists('NgvGuarantor')): $nyG = NgvGuarantor::of($nyUid); ?>
            <section class="pcard" id="ny-guarantor">
              <div class="pcard-head"><h2>Your guarantor</h2></div>
              <div class="pcard-body">
<?php if ($nyG['state'] === 'seen'): ?>                <p><b><?= e($nyG['name']) ?></b> · <?= e($nyG['relationship']) ?></p>
                <p class="pcard-note">They vouch for you on the programme. If that changes, bring your new guarantor to the CACENTRE with their ID.</p>
<?php else: ?>                <p><span class="pchip pchip--red"><?= $nyG['state'] === 'named' ? 'Not seen yet' : 'None on record' ?></span></p>
                <p class="pcard-note">Everyone on NextGen Vanguard needs a guarantor<?= $nyG['name'] !== '' ? ' — you named ' . e($nyG['name']) . ', but they have not come in yet' : '' ?>: an adult who vouches for your character<?= NgvGuarantor::isMinor($nyUid) ? ' (as you are under 18, your parent or guardian)' : '' ?>. Bring them to the CACENTRE with their ID. They are not responsible for your fees.</p>
<?php endif; ?>
              </div>
            </section>
<?php endif; ?>

            <section class="pcard">
              <div class="pcard-head"><h2>Celebrating the cohort</h2><span class="pcard-sub">this week</span></div>
              <div class="pcard-body">
<?php if ($nyWall): ?>
                <ul class="ny-list">
<?php foreach ($nyWall as $w): ?>
                  <li><span class="ny-e" aria-hidden="true"><?= e($w['emoji']) ?></span><span><b><?= e($w['who']) ?></b> — <?= e($w['label']) ?></span><span class="ny-d"><?= e($nyDate($w['on'])) ?></span></li>
<?php endforeach; ?>
                </ul>
<?php else: ?>                <p class="pcard-note">Nothing yet this week. Milestones and shared birthdays show here.</p>
<?php endif; ?>
<?php if ($nyBday): ?>
                <label class="pcard-note" style="display:flex;gap:8px;align-items:center;margin-top:10px">
                  <input type="checkbox" id="nyShare" data-csrf="<?= e($collabCsrf ?? '') ?>"<?= $nyShare ? ' checked' : '' ?>>
                  Show my birthday to the cohort on the day (first name only)
                </label>
                <span class="pcard-note" id="nyShareMsg" aria-live="polite"></span>
                <script>
                (function () {
                  var b = document.getElementById('nyShare'), m = document.getElementById('nyShareMsg'); if (!b) return;
                  b.addEventListener('change', function () {
                    fetch('/portal/prefs.php?action=set_celebrate', { method: 'POST', credentials: 'same-origin',
                      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': b.getAttribute('data-csrf') },
                      body: JSON.stringify({ share: b.checked }) })
                      .then(function (r) { return r.json(); }).catch(function () { return { ok: false }; })
                      .then(function (r) { m.textContent = r && r.ok ? 'Saved.' : 'Not saved. Try again.'; });
                  });
                })();
                </script>
<?php else: ?>                <p class="pcard-note">The NGV office records your birthday; ask them if it is missing, and we will celebrate it.</p>
<?php endif; ?>
              </div>
            </section>
          </div>
        </section>
