<?php
/* portal/views/mentorship.php — Circle of Influence: the one place in the portal for COI.
 *
 * Read top to bottom it answers, in order: what do I do next (the first steps,
 * CoiOnboarding), who is waiting on me (Circles::waiting, answered here: a member
 * asking for a mentor is accepted or declined on this page, never sent to the
 * mentor portal, which a member without a mentor profile cannot open), my circle
 * and the circles I lead, my sessions, my cycles (lib/Cycles: the wider community
 * a circle sits in, drawn here rather than as a second menu entry with a near-
 * identical name), and where the rest of COI lives.
 *
 * Rendered inside the shell, which defines $u, $isOrg, $upcoming, $mentorStats,
 * $mentorHoursLabel and $collabCsrf. */
$coiUid  = (int) $u['id'];
if (class_exists('Circles')) Circles::catchUpLater(); // places members even when the host's scheduled task does not run
/* The hub (coi/_hub.php) is drawn first, into a buffer, inside a closure so its
   many local names never meet the shell's. It hands back the facts this
   Overview needs, so they are read once. */
$coiHubHtml = ''; $coiHub = ['tabs' => []];
try {
    ob_start();
    $coiHub = (static function (array $u): array { require AV_ROOT . '/coi/_hub.php'; return $coiHubOut ?? ['tabs' => []]; })($u);
    $coiHubHtml = (string) ob_get_clean();
} catch (Throwable $e) { if (ob_get_level()) ob_end_clean(); $coiHub = ['tabs' => []]; $coiHubHtml = ''; }
$coiW    = class_exists('Circles') ? Circles::waiting($coiUid) : null;
$coiPlan = $coiHub['plan'] ?? null; $coiNext = null;
if ($coiPlan) $coiNext = array_values(array_filter($coiPlan['steps'], static fn($s) => in_array($s['state'], ['now', 'waiting'], true)))[0] ?? null;
$coiMine   = $coiHub['mine'] ?? null;
$coiLed    = $coiHub['led'] ?? [];
$coiIn     = $coiMine && $coiMine['my_status'] === 'active';
/* Where they stand (Circles::standing): a Lead's own circle is their circle, never "no circle". */
$coiStand  = class_exists('Circles') ? Circles::standing($coiUid) : ['state' => 'none', 'in_circle' => false, 'led' => [], 'top' => false, 'needs_above' => false];
$coiLeadOnly = $coiStand['state'] === 'lead';
/* What to do now (lib/CoiActions.php): real actions, each linked to the form that does it.
   The first steps' own next action is not said twice. */
$coiDo = class_exists('CoiActions') ? CoiActions::for($coiUid) : [];
if ($coiNext && $coiPlan && !$coiPlan['complete']) $coiDo = array_values(array_filter($coiDo, static fn($a) => $a['action'] !== $coiNext['action']));
$coiMentor = (bool) ($coiHub['is_mentor'] ?? false);
$coiHeld   = (int) ($mentorStats['held'] ?? 0) + (int) ($mentorStats['attended'] ?? 0);
/* The tabs: Overview, then the hub's panels. A badge counts what waits on the member there. */
$coiTabLabels = ['overview' => 'Overview', 'circle' => 'My circle', 'lead' => 'Leading', 'mentors' => 'Mentors', 'find' => 'Find a circle'];
$coiTabs  = array_merge(['overview'], $coiHub['tabs']);
$coiBadge = ['overview' => (int) ($coiW['total'] ?? 0), 'lead' => (int) ($coiHub['lead_waiting'] ?? 0), 'circle' => (int) ($coiHub['to_review'] ?? 0)];
/** An onboarding link to /coi/#x stays on this page: #x is a card in one of the panels. */
$coiHere = static fn(string $url): string => str_starts_with($url, '/coi/#') ? substr($url, 5) : $url;
?>
        <section class="pview coi" id="view-mentorship" data-view="mentorship" hidden aria-labelledby="coiH">
          <div class="view-head coi-head">
            <div>
              <h1 id="coiH">Circle of Influence</h1>
              <p class="coi-sub">Your circle, your mentors and your cycles, in one place.</p>
            </div>
          </div>
<?php if ($coiHubHtml !== ''): ?>
          <div class="coi-tabs" role="tablist" aria-label="Circle of Influence">
<?php foreach ($coiTabs as $ti => $tk): $tb = $coiBadge[$tk] ?? 0; ?>
            <button type="button" role="tab" class="coi-tab" id="coiTab-<?= e($tk) ?>" aria-controls="coi-<?= e($tk) ?>" aria-selected="<?= $ti === 0 ? 'true' : 'false' ?>"<?= $ti === 0 ? '' : ' tabindex="-1"' ?>><?= e($coiTabLabels[$tk] ?? $tk) ?><?php if ($tb): ?> <span class="coi-tab-n" aria-label="<?= $tb ?> waiting"><?= $tb ?></span><?php endif; ?></button>
<?php endforeach; ?>
          </div>
<?php endif; ?>
          <section class="coi-panel" id="coi-overview" role="tabpanel" aria-labelledby="coiTab-overview" tabindex="-1">

<?php if ($coiPlan && !$coiPlan['complete']): ?>
          <section class="pcard coi-next" aria-labelledby="coiNextH">
            <div class="pcard-body">
              <p class="coi-k">Your first steps<?= ($coiPlan['role'] ?? '') === 'lead' ? ' as a Lead' : '' ?> · <?= (int) $coiPlan['done'] ?> of <?= (int) $coiPlan['total'] ?> done</p>
              <div class="coi-next-row">
                <div>
                  <h2 id="coiNextH"><?= $coiNext ? ($coiNext['state'] === 'waiting' ? 'Waiting: ' : 'Next: ') . e($coiNext['title']) : 'Your first steps' ?></h2>
<?php if ($coiNext): ?>                  <p class="coi-d"><?= e($coiNext['detail']) ?></p>
<?php endif; ?>
                </div>
<?php if ($coiNext && $coiNext['state'] === 'now'): ?>                <a class="pbtn pbtn-gold" href="<?= e($coiHere($coiNext['url'])) ?>"><?= e($coiNext['action']) ?></a>
<?php endif; ?>
              </div>
              <ol class="coi-steps" aria-label="Steps">
<?php foreach ($coiPlan['steps'] as $i => $st): ?>
                <li class="coi-step coi-step--<?= e($st['state']) ?>"<?= in_array($st['state'], ['now', 'waiting'], true) ? ' aria-current="step"' : '' ?>><span class="coi-step-n" aria-hidden="true"><?= $st['state'] === 'done' ? '✓' : $i + 1 ?></span><span><?= e($st['title']) ?><span class="avn-sr"> (<?= e(['done' => 'done', 'now' => 'next', 'waiting' => 'waiting', 'later' => 'later'][$st['state']] ?? $st['state']) ?>)</span></span></li>
<?php endforeach; ?>
              </ol>
            </div>
          </section>
<?php endif; ?>

<?php if ($coiDo): ?>
          <section class="pcard coi-do" id="coiDo" aria-labelledby="coiDoH">
            <div class="pcard-head"><h2 id="coiDoH">What to do now</h2></div>
            <ul class="pcard-body coi-do-list">
<?php foreach ($coiDo as $di => $da): $daOut = str_starts_with($da['href'], 'http'); ?>
              <li class="coi-do-row coi-do--<?= e($da['tone']) ?>">
                <div><b><?= e($da['title']) ?></b><p class="coi-d"><?= e($da['detail']) ?></p></div>
                <a class="pbtn <?= $di === 0 ? 'pbtn-gold' : 'pbtn-soft' ?>" href="<?= e($da['href']) ?>"<?= $daOut ? ' target="_blank" rel="noopener"' : '' ?>><?= e($da['action']) ?></a>
              </li>
<?php endforeach; ?>
            </ul>
          </section>
<?php endif; ?>

<?php if ($coiIn || $coiLeadOnly || ($coiMine && $coiMine['my_status'] === 'pending')): ?>
          <p class="coi-why"><a href="#coi-welcome" data-coi-welcome>Why your circle exists, and what it asks of you</a></p>
<?php endif; ?>
<?php if ($coiW && ($coiW['total'] || $coiW['asked']['circle'] || $coiW['asked']['mentor'])): ?>
          <section class="pcard coi-req" id="coiRequests" aria-labelledby="coiReqH">
            <div class="pcard-head"><h2 id="coiReqH">Requests<?php if ($coiW['total']): ?> <span class="pchip pchip--gold"><?= (int) $coiW['total'] ?> to answer</span><?php endif; ?></h2></div>
            <div class="pcard-body">
<?php foreach ($coiW['to_answer']['circle'] as $rq): ?>
              <div class="coi-req-row">
                <div><b><?= e($rq['name']) ?></b> asked to join <b><?= e($rq['circle']) ?></b><?php if ($rq['note'] !== ''): ?><br><span class="coi-req-note">“<?= e($rq['note']) ?>”</span><?php endif; ?></div>
                <div class="coi-req-ops">
                  <button type="button" class="pbtn pbtn-gold" data-coi-respond="<?= (int) $rq['row_id'] ?>" data-accept="1">Accept request</button>
                  <button type="button" class="pbtn pbtn-soft" data-coi-respond="<?= (int) $rq['row_id'] ?>" data-accept="0">Decline request</button>
                </div>
              </div>
<?php endforeach; ?>
<?php foreach ($coiW['to_answer']['mentor'] as $mr): ?>
              <div class="coi-req-row">
                <div><b><?= e($mr['name']) ?></b> asked you to mentor them<?php if ($mr['message'] !== ''): ?><br><span class="coi-req-note">“<?= e($mr['message']) ?>”</span><?php endif; ?></div>
                <div class="coi-req-ops">
                  <button type="button" class="pbtn pbtn-gold" data-mentor-respond="<?= (int) $mr['id'] ?>" data-accept="1">Accept request</button>
                  <button type="button" class="pbtn pbtn-soft" data-mentor-respond="<?= (int) $mr['id'] ?>" data-accept="0">Decline request</button>
                </div>
              </div>
<?php endforeach; ?>
<?php if ($coiW['asked']['circle']): $ac = $coiW['asked']['circle']; ?>
              <p class="coi-req-mine">You asked to join <b><?= e($ac['name']) ?></b><?= $ac['lead'] !== '' ? ' (Lead: ' . e($ac['lead']) . ')' : '' ?>. Waiting for the Lead to reply.</p>
<?php endif; ?>
<?php foreach ($coiW['asked']['mentor'] as $am): ?>
              <p class="coi-req-mine">You asked <b><?= e($am['name']) ?></b> to mentor you. Waiting for a reply.</p>
<?php endforeach; ?>
              <p class="coi-req-msg" role="status" aria-live="polite"></p>
            </div>
          </section>
<?php endif; ?>

          <div class="coi-grid">
            <section class="pcard" aria-labelledby="coiCircleH">
              <div class="pcard-head"><h2 id="coiCircleH">Your circle</h2></div>
              <div class="pcard-body">
<?php if ($coiMine && $coiMine['my_status'] === 'active'): ?>
                <p class="coi-circle-name"><?= e($coiMine['name']) ?></p>
<?php $coiWho = array_filter([$coiMine['lead_name'] !== '' ? 'Lead: ' . $coiMine['lead_name'] : '', $coiMine['partners'] ? 'COI partner: ' . implode(', ', array_column($coiMine['partners'], 'name')) : '']); ?>
<?php if ($coiWho): ?>                <p class="coi-d"><?= e(implode(' · ', $coiWho)) ?></p>
<?php endif; ?>
<?php if ($coiMine['members']): ?>                <ul class="coi-chips" aria-label="Members">
<?php foreach ($coiMine['members'] as $mb): ?>                  <li><?= e($mb['name']) ?><?= (int) $mb['id'] === $coiUid ? ' (you)' : '' ?></li>
<?php endforeach; ?>                </ul>
<?php endif; ?>
                <a class="pbtn pbtn-soft" href="#my-circle">Open my circle</a>
<?php elseif ($coiMine && $coiMine['my_status'] === 'pending'): ?>
                <p class="coi-d">You asked to join <b><?= e($coiMine['name']) ?></b>. The Lead has not replied yet.</p>
                <a class="pbtn pbtn-soft" href="#find-a-circle">See other circles</a>
<?php elseif ($coiLeadOnly): $lc0 = $coiStand['led'][0]; ?>
                <p class="coi-circle-name"><?= e($lc0['name']) ?></p>
                <p class="coi-d">You lead it · <?= count($lc0['members']) ?>/<?= Circles::size() ?> members<?= ($lc0['meets'] ?? '') !== '' ? ' · Meets ' . e($lc0['meets']) : '' ?></p>
<?php if ($lc0['members']): ?>                <ul class="coi-chips" aria-label="Members">
<?php foreach ($lc0['members'] as $mb): ?>                  <li><?= e($mb['name']) ?></li>
<?php endforeach; ?>                </ul>
<?php endif; ?>
                <p class="coi-ops"><a class="pbtn pbtn-gold" href="#circle-<?= (int) $lc0['id'] ?>">Manage my circle</a><a class="pbtn pbtn-soft" href="#circle-board">Post to my circle</a></p>
<?php if ($coiStand['top']): ?>                <p class="coi-d coi-top">Nobody is above your level, so you lead: you can open circles at any level below yours.</p>
<?php endif; ?>
<?php else: ?>
<?php $np = class_exists('Circles') ? Circles::notPlaced((int) $coiUid) : ['text' => 'You are not in a circle yet.', 'label' => 'Find a circle']; ?>
                <p class="coi-d"><?= e($np['text']) ?></p>
                <a class="pbtn pbtn-gold" href="#find-a-circle"><?= e($np['label']) ?></a>
<?php endif; ?>
<?php foreach ($coiLed as $li => $lc): if ($coiLeadOnly && $li === 0) continue; $lr = count($lc['requests'] ?? []); ?>
                <div class="coi-led">
                  <p><b>You lead <?= e($lc['name']) ?></b> · <?= count($lc['members'] ?? []) ?>/<?= class_exists('Circles') ? Circles::size() : 5 ?> members<?= $lr ? ' · ' . $lr . ' waiting' : '' ?></p>
                  <a class="pcard-link" href="#circle-<?= (int) $lc['id'] ?>">Manage this circle →</a>
                </div>
<?php endforeach; ?>
              </div>
            </section>

            <section class="pcard" id="mentorSchedule" data-csrf="<?= e($collabCsrf) ?>" aria-labelledby="coiSchedH">
              <div class="pcard-head"><h2 id="coiSchedH">Your sessions</h2></div>
              <div class="pcard-body">
<?php if ($upcoming): ?>                <ul class="mini-sched">
<?php foreach (array_slice($upcoming, 0, 6) as $s): $sd = strtotime((string) $s['when'] . ' UTC') ?: time();
                $mst = $s['ended_at'] !== '' ? 'done' : ($s['live'] ? 'live' : 'idle'); ?>
                  <li class="msi" data-session="<?= (int) $s['id'] ?>" data-meet="<?= e($s['meet_url']) ?>" data-state="<?= $mst ?>" data-started="<?= e($s['started_at']) ?>" data-source="<?= e((string) ($s['source'] ?? '')) ?>">
                    <div class="msi-top">
                      <span class="ms-when"><?= e(date('j M', $sd)) ?> · <?= e(date('g:ia', $sd)) ?></span>
                      <span class="ms-title"><?= e($s['title']) ?> <span class="ms-with">· <?= e($s['role']) ?> <?= e($s['with']) ?></span></span>
                    </div>
                    <div class="msi-meet">
                      <button type="button" class="pbtn pbtn-gold msi-start"<?= $mst === 'done' ? ' hidden' : '' ?>><?= $s['live'] ? 'Join meeting' : 'Start meeting' ?></button>
                      <span class="msi-log"><?php
                        if ($s['ended_at'] !== '') {
                            $src = (string) ($s['source'] ?? '');
                            $vcls = in_array($src, ['meet', 'reports'], true) ? 'msi-verified' : 'msi-provisional';
                            echo '✓ Logged ' . e(self_fmt_dur((int) $s['duration_min'])) . ' · ' . e(date('g:ia', strtotime($s['started_at'] . ' UTC') ?: time())) . '–' . e(date('g:ia', strtotime($s['ended_at'] . ' UTC') ?: time()));
                            echo ' <span class="msi-src ' . $vcls . '">' . e(self_meet_source($src)) . '</span>';
                        }
                        elseif ($s['live']) { echo '<span class="msi-live"><span class="dot-live"></span>Live · <span class="msi-timer" aria-label="Elapsed meeting time">…</span></span>'; }
                      ?></span>
                    </div>
                  </li>
<?php endforeach; ?>                </ul>
                <p class="msi-note">Start the meeting from here and the hours are logged for you, checked against Google Meet’s own record.</p>
<?php elseif ($coiLed): ?>                <p class="coi-d">No sessions booked yet. You lead <?= e($coiLed[0]['name']) ?>: one invite goes to every member.</p>
<?php if (!array_filter($coiDo, static fn($a) => str_starts_with($a['key'], 'schedule-'))): /* said once: What to do now has it */ ?>
                <a class="pbtn pbtn-gold" href="#circle-<?= (int) $coiLed[0]['id'] ?>">Schedule a session</a>
<?php endif; ?>
<?php else: ?>                <p class="coi-d">No sessions booked. Your Lead or mentor sends the invitation.</p>
<?php endif; ?>
<?php if ($coiHeld > 0): ?>
                <dl class="coi-stats" aria-label="Your mentorship so far">
                  <div><dt><?= e($mentorHoursLabel) ?></dt><dd>Hours logged</dd></div>
                  <div><dt><?= (int) $mentorStats['attended'] ?></dt><dd>Attended</dd></div>
                  <div><dt><?= (int) $mentorStats['held'] ?></dt><dd>Held</dd></div>
                  <div><dt><?= $mentorStats['rate'] !== null ? (int) $mentorStats['rate'] . '%' : '—' ?></dt><dd>Consistency</dd></div>
                </dl>
<?php endif; ?>
              </div>
            </section>
          </div>

<?php if ($isOrg) require __DIR__ . '/cycles.php'; ?>

          <nav class="pcard coi-more" aria-labelledby="coiMoreH">
            <div class="pcard-head"><h2 id="coiMoreH">More in COI</h2></div>
            <ul class="coi-links">
<?php if ($coiIn || $coiLed): ?>              <li><a href="#journey">See my leadership journey<span>Formation to promotion, read from your records</span></a></li>
              <li><a href="#reports">Write an Influence Report<span>With your Lead and partners, each session</span></a></li>
<?php endif; ?>
              <li><a href="/coi/network/">Browse the network of circles<span>Every circle, by level and Lead</span></a></li>
              <li><a href="/coi/start/">Read how circles work<span>The five steps, in plain words</span></a></li>
<?php if ($coiMentor): ?>              <li><a href="/coi/mentor/">Open the mentor portal<span>Your mentees, sessions and training</span></a></li>
<?php else: ?>              <li><a href="#become">Become a mentor<span>Publish a profile; staff approve it</span></a></li>
<?php endif; ?>
              <li><a href="<?= $coiIn ? '#concern' : '/safeguarding/' ?>">Raise a concern<span>Privately, without telling your Lead</span></a></li>
            </ul>
          </nav>
          </section>
<?= $coiHubHtml ?>
          <script src="<?= e(av_asset('/portal/coi-requests.js')) ?>" defer></script>
<?php if ($coiHubHtml !== ''): ?>          <script src="<?= e(av_asset('/coi/coi.js')) ?>" defer></script>
          <script src="<?= e(av_asset('/portal/circle-board.js')) ?>" defer></script>
          <script src="<?= e(av_asset('/portal/coi-tabs.js')) ?>" defer></script>
<?php endif; ?>
        </section>
