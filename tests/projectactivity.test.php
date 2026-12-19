<?php
/**
 * tests/projectactivity.test.php — a project's events, collaborations, timeline and
 * documentation (lib/ProjectActivity.php, ADR 0031).
 *
 * Pinned: only people involved add events and collaborations; whoever added one, or a
 * lead, changes or removes it, nobody else; an archived project takes nothing new; dates
 * are real dates, links are https, kinds are the listed ones, a collaborator is listed once;
 * every write is audited; the timeline shows published reports and never drafts, newest
 * first; documentation is the documents and links in the evidence plus published reports.
 */
declare(strict_types=1);

$pdo = Database::pdo();
Notifications::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
ProjectActivity::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")
        ->execute(["$who $sfx", strtolower($who) . ".pa.$sfx@example.org", gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$lead = $mk('Lead');
$mem = $mk('Mem');
$mem2 = $mk('Mem2');
$out = $mk('Out');
$audits = static function (string $action, int $pid) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'project:' . $pid]);
    return (int) $st->fetchColumn();
};
$pid = (int) (WorkProjects::create($pdo, $lead, ['title' => "Activity $sfx", 'starts_on' => '2026-01-10'])['id'] ?? 0);
ck('projectactivity: a project to work on', $pid > 0);
WorkProjects::tag($pdo, $pid, $lead, $mem);
WorkProjects::tag($pdo, $pid, $lead, $mem2);

/* ── events ───────────────────────────────────────────────────────────── */
$ev = ['title' => 'Town hall', 'kind' => 'meeting', 'on_date' => '2026-02-03', 'place' => 'Ikeja', 'summary' => 'We <b>met</b>.', 'attendance' => 40];
$r = ProjectActivity::saveEvent($pdo, $pid, $out, $ev);
ck('projectactivity: somebody not involved adds no event (403)', !$r['ok'] && WorkProjects::status($r) === 403);
$r = ProjectActivity::saveEvent($pdo, $pid, $mem, $ev);
$eid = (int) ($r['id'] ?? 0);
ck('projectactivity: a member involved adds an event', $r['ok'] && $eid > 0);
ck('projectactivity: …audited', $audits('project_event_add', $pid) === 1);
$list = ProjectActivity::events($pdo, $pid, $mem);
ck('projectactivity: …tags stripped from what is typed', ($list[0]['summary'] ?? '') === 'We met.');
ck('projectactivity: …its adder may change it', ($list[0]['may_edit'] ?? false) === true);
ck('projectactivity: …another member may not', (ProjectActivity::events($pdo, $pid, $mem2)[0]['may_edit'] ?? true) === false);
ck('projectactivity: …a lead may', (ProjectActivity::events($pdo, $pid, $lead)[0]['may_edit'] ?? false) === true);
foreach ([['on_date' => '2026-02-30'], ['on_date' => '03/02/2026'], ['kind' => 'party'], ['title' => 'x'], ['attendance' => -1]] as $bad) {
    $r = ProjectActivity::saveEvent($pdo, $pid, $mem, $bad + $ev);
    ck('projectactivity: a bad event is refused (' . key($bad) . ') with 422', !$r['ok'] && WorkProjects::status($r) === 422);
}
$r = ProjectActivity::saveEvent($pdo, $pid, $mem2, ['event_id' => $eid] + $ev);
ck('projectactivity: another member changes nobody else\'s event (403)', !$r['ok'] && $r['code'] === 'not_yours');
$r = ProjectActivity::saveEvent($pdo, $pid, $lead, ['event_id' => $eid, 'title' => 'Town hall, day one'] + $ev);
ck('projectactivity: a lead changes it', $r['ok'] && ProjectActivity::events($pdo, $pid, $lead)[0]['title'] === 'Town hall, day one');
ck('projectactivity: …audited with what changed', $audits('project_event_edit', $pid) === 1);
$other = (int) (WorkProjects::create($pdo, $mem2, ['title' => "Other $sfx"])['id'] ?? 0);
$r = ProjectActivity::saveEvent($pdo, $other, $mem2, ['event_id' => $eid] + $ev);
ck('projectactivity: an event is not changed through another project', !$r['ok'] && $r['code'] === 'not_found');
ck('projectactivity: another member removes nobody else\'s event', ProjectActivity::removeEvent($pdo, $eid, $mem2)['code'] === 'not_yours');
ck('projectactivity: somebody not involved removes nothing', ProjectActivity::removeEvent($pdo, $eid, $out)['code'] === 'not_yours');
$e2 = (int) ProjectActivity::saveEvent($pdo, $pid, $mem2, ['title' => 'Clean-up', 'on_date' => '2026-03-01'] + $ev)['id'];
ck('projectactivity: its adder removes their own event', ProjectActivity::removeEvent($pdo, $e2, $mem2)['ok']);
ck('projectactivity: …audited', $audits('project_event_remove', $pid) === 1);

/* ── collaborations ───────────────────────────────────────────────────── */
$pa = ['name' => "Ikeja Youth Trust $sfx", 'kind' => 'organisation', 'contribution' => 'The hall', 'url' => 'https://example.org/iyt'];
$r = ProjectActivity::savePartner($pdo, $pid, $out, $pa);
ck('projectactivity: somebody not involved lists no collaborator (403)', !$r['ok'] && WorkProjects::status($r) === 403);
$r = ProjectActivity::savePartner($pdo, $pid, $mem, $pa);
$cid = (int) ($r['id'] ?? 0);
ck('projectactivity: a member involved lists a collaborator', $r['ok'] && $cid > 0);
ck('projectactivity: …audited', $audits('project_partner_add', $pid) === 1);
ck('projectactivity: …only once, whatever the case', !ProjectActivity::savePartner($pdo, $pid, $lead, ['name' => strtoupper($pa['name'])] + $pa)['ok']);
foreach (['http://example.org', 'javascript:alert(1)', 'https://'] as $u) ck("projectactivity: the link $u is refused", !ProjectActivity::savePartner($pdo, $pid, $mem, ['name' => "N $u $sfx", 'url' => $u] + $pa)['ok']);
ck('projectactivity: a kind that is not one is refused', !ProjectActivity::savePartner($pdo, $pid, $mem, ['name' => "K $sfx", 'kind' => 'cult'] + $pa)['ok']);
ck('projectactivity: no link is fine', ProjectActivity::savePartner($pdo, $pid, $mem2, ['name' => "Ward 4 $sfx", 'kind' => 'community', 'url' => ''] + $pa)['ok']);
ck('projectactivity: another member changes nobody else\'s collaboration', ProjectActivity::savePartner($pdo, $pid, $mem2, ['partner_id' => $cid] + $pa)['code'] === 'not_yours');
ck('projectactivity: another member removes nobody else\'s collaboration', ProjectActivity::removePartner($pdo, $cid, $mem2)['code'] === 'not_yours');
ck('projectactivity: a lead changes it', ProjectActivity::savePartner($pdo, $pid, $lead, ['partner_id' => $cid, 'contribution' => 'The hall and chairs'] + $pa)['ok']);
ck('projectactivity: …audited', $audits('project_partner_edit', $pid) === 1);

/* ── timeline and documentation ───────────────────────────────────────── */
WorkProjects::addEvidence($pdo, $pid, $mem, 'link', null, 'https://example.org/minutes', 'Minutes');
$draft = WorkProjects::saveReport($pdo, $pid, $mem, ['title' => "Secret draft $sfx", 'body' => 'Not yet ready for anyone.', 'period_on' => '2026-02-04']);
$pub = WorkProjects::saveReport($pdo, $pid, $mem, ['title' => "First report $sfx", 'body' => 'What we did in February.', 'period_on' => '2026-02-05']);
WorkProjects::publishReport($pdo, (int) $pub['id'], $lead);
$t = ProjectActivity::timeline($pdo, $pid);
$texts = implode("\n", array_column($t, 'text'));
ck('projectactivity: the timeline has the start', str_contains($texts, 'The project started'));
ck('projectactivity: …the event', str_contains($texts, 'Town hall, day one'));
ck('projectactivity: …the collaboration', str_contains($texts, 'Began working with Ikeja Youth Trust'));
ck('projectactivity: …people joining', str_contains($texts, "Mem $sfx joined"));
ck('projectactivity: …the published report', str_contains($texts, "First report $sfx"));
ck('projectactivity: …never a draft', !str_contains($texts, 'Secret draft'));
$dates = array_column($t, 'date');
$sorted = $dates; rsort($sorted);
ck('projectactivity: …newest first', $dates === $sorted);
$docs = ProjectActivity::documentation($pdo, $pid);
$dt = array_column($docs, 'title');
ck('projectactivity: documentation has the link', in_array('Minutes', $dt, true));
ck('projectactivity: …and the published report', in_array("First report $sfx", $dt, true));
ck('projectactivity: …not the draft', !in_array("Secret draft $sfx", $dt, true));
$d = WorkProjects::detail($pdo, $pid, $mem);
ck('projectactivity: the project detail carries all four', isset($d['events'], $d['partners'], $d['timeline'], $d['documentation']) && count($d['events']) === 1 && count($d['partners']) === 2);

/* ── archived ─────────────────────────────────────────────────────────── */
WorkProjects::update($pdo, $pid, $lead, ['status' => 'archived']);
ck('projectactivity: an archived project takes no event', ProjectActivity::saveEvent($pdo, $pid, $lead, $ev)['code'] === 'archived');
ck('projectactivity: …and no collaborator', ProjectActivity::savePartner($pdo, $pid, $lead, ['name' => "Late $sfx"] + $pa)['code'] === 'archived');
ck('projectactivity: a project that does not exist takes nothing (404)', WorkProjects::status(ProjectActivity::saveEvent($pdo, 99999999, $lead, $ev)) === 404);
