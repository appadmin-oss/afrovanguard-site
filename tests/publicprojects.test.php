<?php
/**
 * tests/publicprojects.test.php — the public project record (lib/PublicProjects.php, ADR 0042).
 *
 * Pinned: only a lead asks to publish, and only a project that is ready (under an initiative,
 * a real summary, an event or a published report); staff decide, never on a project they are
 * part of; sending back and withdrawing need a reason; nothing unpublished is readable; the
 * record names people with a public page (children too) and counts everyone else, never
 * never an email; only evidence a lead chose is shown, a photo only with consent and never
 * one with a recognised child unless the guardian's consent is confirmed too; partner links are https only; every step is audited; the
 * ledger counts published projects only; the pages render and escape what members typed.
 */
declare(strict_types=1);

$pdo = Database::pdo();
Notifications::ensure();
WorkProjects::ensure();
Birthdays::ensure();
require_once AV_ROOT . '/lib/people.php';
av_team_ensure($pdo);
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
ProjectActivity::ensure();
PublicProjects::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who, int $birthYear = 0) use ($pdo, $sfx): array {
    $email = strtolower($who) . ".pp.$sfx@example.org";
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")
        ->execute(["$who $sfx", $email, gmdate('Y-m-d H:i:s')]);
    $id = (int) $pdo->lastInsertId();
    if ($birthYear > 0) $pdo->prepare("UPDATE lms_users SET birth_year = ?, birthday = '01-01' WHERE id = ?")->execute([$birthYear, $id]);
    return ['id' => $id, 'email' => $email];
};
$lead = $mk('Lead');
$mem = $mk('Mem');
$kid = $mk('Kid', (int) gmdate('Y') - 12);
$staff = $mk('Staff');
/* A public People page for the lead and for the child (named, as their People page names them). */
foreach ([[$lead, 'Lead'], [$kid, 'Kid']] as [$u, $nm]) {
    $pdo->prepare("INSERT INTO team (name, role, email, active) VALUES (?, 'Volunteer', ?, 1)")->execute(["$nm Person $sfx", $u['email']]);
}
$audits = static function (string $action, int $pid) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'project:' . $pid]);
    return (int) $st->fetchColumn();
};
$parents = WorkProjects::parents();
$sts = 0;
foreach ($parents as $pid0 => $name) if (stripos((string) $name, 'Street') !== false) $sts = (int) $pid0;
ck('publicprojects: Street-To-Stardom is a parent to choose', $sts > 0);

$pid = (int) (WorkProjects::create($pdo, $lead['id'], ['title' => "Record $sfx <b>bold</b>", 'starts_on' => '2026-01-10'])['id'] ?? 0);
ck('publicprojects: a project to publish', $pid > 0);
WorkProjects::tag($pdo, $pid, $lead['id'], $mem['id']);
/* A child cannot be tagged by hand; one confirmed from a photo is on the project all the same. */
$pdo->prepare("INSERT INTO work_project_people (project_id, user_id, role, source, tagged_by, created_at) VALUES (?,?,'member','photo',?,?)")->execute([$pid, $kid['id'], $lead['id'], gmdate('Y-m-d H:i:s')]);

/* ── asking ───────────────────────────────────────────────────────────── */
$r = PublicProjects::ask($pdo, $pid, $mem['id']);
ck('publicprojects: a member who is not a lead cannot ask (not_lead)', !$r['ok'] && $r['code'] === 'not_lead');
$r = PublicProjects::ask($pdo, $pid, $lead['id']);
ck('publicprojects: "Across Afrovanguard" (no initiative) is never the reason it is refused', !$r['ok'] && $r['code'] === 'not_ready' && !str_contains($r['error'], 'initiative') && str_contains($r['error'], 'summary'));
$base = ['title' => "Record $sfx", 'parent_id' => $sts, 'starts_on' => '2026-01-10', 'location' => 'Alimosho'];
WorkProjects::update($pdo, $pid, $lead['id'], $base + ['summary' => 'Too short.']);
$r = PublicProjects::ask($pdo, $pid, $lead['id']);
ck('publicprojects: a short summary → not ready', !$r['ok'] && $r['code'] === 'not_ready' && str_contains($r['error'], 'summary'));
$summary = 'A real summary of what this project did, who it served and where it happened, for the public record.';
WorkProjects::update($pdo, $pid, $lead['id'], $base + ['summary' => $summary]);
$r = PublicProjects::ask($pdo, $pid, $lead['id']);
ck('publicprojects: nothing done yet (no event, no report) → not ready', !$r['ok'] && $r['code'] === 'not_ready' && str_contains($r['error'], 'event'));
ProjectActivity::saveEvent($pdo, $pid, $lead['id'], ['title' => 'Launch', 'kind' => 'launch', 'on_date' => '2026-02-01', 'place' => 'Ikotun', 'summary' => 'Opened.', 'attendance' => 120]);
ProjectActivity::savePartner($pdo, $pid, $lead['id'], ['name' => "Safe Partner $sfx", 'kind' => 'school', 'contribution' => 'Hall', 'url' => 'https://example.org/']);
ProjectActivity::savePartner($pdo, $pid, $lead['id'], ['name' => "Plain Partner $sfx", 'kind' => 'company', 'contribution' => 'Food', 'url' => '']);
ck('publicprojects: before asking, nothing is readable', PublicProjects::record($pdo, $pid) === null);
$r = PublicProjects::ask($pdo, $pid, $lead['id']);
ck('publicprojects: a ready project\'s lead asks', $r['ok'] && PublicProjects::state($pdo, $pid)['state'] === 'asked');
ck('publicprojects: …audited', $audits('project_publish_ask', $pid) === 1);
ck('publicprojects: …asking again changes nothing', !empty(PublicProjects::ask($pdo, $pid, $lead['id'])['unchanged']));
ck('publicprojects: …still not readable while waiting', PublicProjects::record($pdo, $pid) === null);
ck('publicprojects: …in the Studio queue', in_array($pid, array_column(PublicProjects::queue($pdo, 'asked'), 'id'), true));

/* ── deciding ─────────────────────────────────────────────────────────── */
$r = PublicProjects::decide($pdo, $pid, 'publish', '', $lead['email']);
ck('publicprojects: somebody on the project never decides it (own_record)', !$r['ok'] && $r['code'] === 'own_record' && PublicProjects::state($pdo, $pid)['state'] === 'asked');
$r = PublicProjects::decide($pdo, $pid, 'publish', '', $mem['email']);
ck('publicprojects: …nor does a member on it', !$r['ok'] && $r['code'] === 'own_record');
$r = PublicProjects::decide($pdo, $pid, 'return', 'no', $staff['email']);
ck('publicprojects: sending back needs a reason', !$r['ok'] && $r['code'] === 'invalid');
$r = PublicProjects::decide($pdo, $pid, 'withdraw', 'Not yet published', $staff['email']);
ck('publicprojects: only a published record is withdrawn', !$r['ok'] && $r['code'] === 'invalid');
$r = PublicProjects::decide($pdo, $pid, 'erase', '', $staff['email']);
ck('publicprojects: an unknown verb is refused', !$r['ok'] && $r['code'] === 'invalid');
$r = PublicProjects::decide($pdo, $pid, 'return', 'Add the closing report first.', $staff['email']);
ck('publicprojects: staff send it back with a note', $r['ok'] && PublicProjects::state($pdo, $pid)['state'] === 'returned' && PublicProjects::state($pdo, $pid)['note'] === 'Add the closing report first.');
ck('publicprojects: …audited as staff', $audits('project_return', $pid) === 1);
PublicProjects::ask($pdo, $pid, $lead['id']);
$r = PublicProjects::decide($pdo, $pid, 'publish', '', $staff['email']);
ck('publicprojects: staff not on the project publish it', $r['ok'] && PublicProjects::isPublished($pdo, $pid));
ck('publicprojects: …audited', $audits('project_publish', $pid) === 1);

/* ── the record ───────────────────────────────────────────────────────── */
$rec = PublicProjects::record($pdo, $pid);
ck('publicprojects: a published record is readable', is_array($rec) && $rec['title'] === "Record $sfx");
ck('publicprojects: …under its initiative', $rec['initiative']['slug'] === 'sts');
ck('publicprojects: …with its event and its count', count($rec['events']) === 1 && $rec['counts']['reached'] === 120);
$names = array_column($rec['people'], 'name');
ck('publicprojects: the adult lead with a People page is named', in_array("Lead Person $sfx", $names, true));
ck('publicprojects: a child with a People page is named too (they take part with consent)', in_array("Kid Person $sfx", $names, true));
ck('publicprojects: …everyone is counted', $rec['people_total'] === 3);
$json = json_encode($rec);
ck('publicprojects: no email anywhere in the record', !str_contains((string) $json, '@example.org'));
$byName = array_column($rec['partners'], 'url', 'name');
ck('publicprojects: an https partner link is kept', ($byName["Safe Partner $sfx"] ?? '') === 'https://example.org/');
ck('publicprojects: …a partner without one has none', ($byName["Plain Partner $sfx"] ?? 'x') === '');
ck('publicprojects: the record counts its audit trail', $rec['changes'] >= 5);
ck('publicprojects: the address is /projects/record/<id>-<slug>/', $rec['url'] === '/projects/record/' . $pid . '-record-' . $sfx . '/');

/* A partner link that is not https never reaches the page (stored directly: savePartner refuses it). */
$pdo->prepare("INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute([$pid, "Bad Partner $sfx", 'company', '', 'javascript:alert(1)', $lead['id'], gmdate('Y-m-d H:i:s')]);
$byName = array_column(PublicProjects::record($pdo, $pid)['partners'], 'url', 'name');
ck('publicprojects: a javascript: partner link is dropped', ($byName["Bad Partner $sfx"] ?? 'x') === '');

/* ── evidence on the record ───────────────────────────────────────────── */
$ev = static function (string $kind, string $url, string $cap) use ($pdo, $pid, $lead): int {
    $pdo->prepare('INSERT INTO work_project_evidence (project_id, kind, url, caption, uploaded_by, created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$pid, $kind, $url, $cap, $lead['id'], gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$ph = $ev('photo', '/uploads/projects/a.jpg', 'Group photo');
$phKid = $ev('photo', '/uploads/projects/b.jpg', 'With the children');
$doc = $ev('document', '/uploads/projects/r.pdf', 'Budget');
$hidden = $ev('photo', '/uploads/projects/c.jpg', 'Not chosen');
ck('publicprojects: evidence nobody chose is not on the record', PublicProjects::record($pdo, $pid)['photos'] === []);
$r = PublicProjects::showEvidence($pdo, $ph, $mem['id'], true, true);
ck('publicprojects: only a lead chooses what the public sees (not_lead)', !$r['ok'] && $r['code'] === 'not_lead');
$r = PublicProjects::showEvidence($pdo, $ph, $lead['id'], true, false);
ck('publicprojects: a photo needs the lead\'s word on consent', !$r['ok'] && $r['code'] === 'no_consent');
$r = PublicProjects::showEvidence($pdo, $ph, $lead['id'], true, true);
ck('publicprojects: with consent it is shown', $r['ok'] && in_array($ph, PublicProjects::shownIds($pdo, $pid), true));
ck('publicprojects: …audited', $audits('evidence_show_public', $pid) === 1);
$pdo->prepare("INSERT INTO work_photo_faces (evidence_id, box, person_id, status, created_at) VALUES (?, '1,1,10,10', ?, 'confirmed', ?)")->execute([$phKid, $kid['id'], gmdate('Y-m-d H:i:s')]);
$r = PublicProjects::showEvidence($pdo, $phKid, $lead['id'], true, true);
ck('publicprojects: a photo with a recognised child needs the guardian\'s consent confirmed as well', !$r['ok'] && $r['code'] === 'guardian_consent' && !in_array($phKid, PublicProjects::shownIds($pdo, $pid), true));
$r = PublicProjects::showEvidence($pdo, $phKid, $lead['id'], true, false, true);
ck('publicprojects: …and still the general consent', !$r['ok'] && $r['code'] === 'no_consent');
$r = PublicProjects::showEvidence($pdo, $phKid, $lead['id'], true, true, true);
ck('publicprojects: …with both, it is shown', $r['ok'] && in_array($phKid, PublicProjects::shownIds($pdo, $pid), true));
$st = $pdo->prepare("SELECT COUNT(*) FROM lms_audit WHERE target = ? AND action = 'evidence_show_public' AND detail LIKE '%guardian%'");
$st->execute(['project:' . $pid]);
ck('publicprojects: …and the audit trail records the guardian\'s consent', (int) $st->fetchColumn() === 1);
PublicProjects::showEvidence($pdo, $phKid, $lead['id'], false, false);
$r = PublicProjects::showEvidence($pdo, $doc, $lead['id'], true, false);
ck('publicprojects: a document needs no photo consent', $r['ok']);
$rec = PublicProjects::record($pdo, $pid);
ck('publicprojects: the record shows exactly the chosen photo', array_column($rec['photos'], 'url') === ['/uploads/projects/a.jpg']);
ck('publicprojects: …and the chosen document', array_column($rec['documents'], 'url') === ['/uploads/projects/r.pdf']);
ck('publicprojects: the card\'s cover is the chosen photo', ($rec['cover']['url'] ?? '') === '/uploads/projects/a.jpg');
$r = PublicProjects::showEvidence($pdo, $ph, $lead['id'], false, false);
ck('publicprojects: a lead takes a photo off again', $r['ok'] && PublicProjects::record($pdo, $pid)['photos'] === []);

/* ── the ledger and the cards ─────────────────────────────────────────── */
$quiet = (int) (WorkProjects::create($pdo, $lead['id'], $base + ['title' => "Quiet $sfx", 'summary' => $summary])['id'] ?? 0);
ProjectActivity::saveEvent($pdo, $quiet, $lead['id'], ['title' => 'Unseen', 'kind' => 'meeting', 'on_date' => '2026-03-01', 'attendance' => 999]);
$ids = array_column(PublicProjects::cards($pdo, 'sts', 1000), 'id');
ck('publicprojects: the cards hold the published project', in_array($pid, $ids, true));
ck('publicprojects: …never an unpublished one', !in_array($quiet, $ids, true));
$all = array_sum(array_map(static fn($c) => $c['counts']['reached'], PublicProjects::cards($pdo, '', 10000)));
ck('publicprojects: the ledger adds up published projects only', PublicProjects::ledger($pdo)['reached'] === $all);
ck('publicprojects: the partners list is published projects\' only', in_array("Safe Partner $sfx", array_column(PublicProjects::partnersAll($pdo), 'name'), true));

/* ── the pages ────────────────────────────────────────────────────────── */
/* The page 301s any address that is not its canonical one, so set the address the browser would ask for. */
$keepUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/projects/record/' . $pid . '-wrong-slug/';
$wrong = render_page(AV_ROOT . '/projects/record.php', ['id' => (string) $pid]);
ck('publicprojects: a wrong slug renders nothing (it is sent to the canonical address)', !str_contains($wrong, "Record $sfx"));
$_SERVER['REQUEST_URI'] = PublicProjects::record($pdo, $pid)['url'];
$html = render_page(AV_ROOT . '/projects/record.php', ['id' => (string) $pid]);
ck('publicprojects: the record says what type of project it is, in the hero (ADR 0079)', str_contains($html, '<span>' . WorkProjects::TYPES[WorkProjects::typeOf($pdo, (array) WorkProjects::get($pdo, $pid))] . ' project</span></p>')
   && (bool) preg_match('~<p class="avpj-hero-k">.*?<span>(Solo|Collaborative|General) project</span></p>~', $html));
ck('publicprojects: the record page renders the title', str_contains($html, "Record $sfx") && !str_contains($html, 'render_page: threw'));
ck('publicprojects: …says how it is kept', str_contains($html, 'How this record is kept') && str_contains($html, 'Save this record as PDF'));
ck('publicprojects: …names the lead and the child, as their People pages do', str_contains($html, "Lead Person $sfx") && str_contains($html, "Kid Person $sfx"));
ck('publicprojects: …no email on the page', !str_contains($html, ".pp.$sfx@example.org"));
$html = render_page(AV_ROOT . '/projects/record.php', ['id' => (string) $quiet]);
ck('publicprojects: an unpublished record is a 404 page', str_contains($html, 'This record is not published') && !str_contains($html, 'Unseen'));
$html = render_page(AV_ROOT . '/projects/partners/index.php');
ck('publicprojects: the partner page lists the initiatives and the partner', str_contains($html, 'Where the work sits') && str_contains($html, "Safe Partner $sfx"));
ck('publicprojects: …says how to partner and whom to write to', str_contains($html, 'Ways to partner') && str_contains($html, 'Send a partnership enquiry') && str_contains($html, 'href="/partner/"'));
ck('publicprojects: …the closing call shows no bare email address beside the button', !str_contains($html, 'class="cta-mail"'));
ck('publicprojects: …never shouts a row of zeros (an initiative with nothing published says so)', str_contains($html, 'First project records in review') && !preg_match('~<dd>0</dd>~', $html));
ck('publicprojects: …no email of a person on the page', !str_contains($html, ".pp.$sfx@example.org"));
$html = render_page(AV_ROOT . '/projects/sts/index.php');
ck('publicprojects: Street-To-Stardom\'s page lists the work under it', str_contains($html, 'The work under Street-To-Stardom') && str_contains($html, "Record $sfx"));

/* ── partners: on the project page and the People page, only from published records ── */
$pdo->prepare("INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute([$pid, "Past Partner $sfx", 'person', 'Ran the drama workshop.', '', $lead['id'], gmdate('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)")
    ->execute([$quiet, "Unseen Partner $sfx", 'company', '', '', $lead['id'], gmdate('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO team (name, role, body, office, tagline, active) VALUES (?, 'Former Project Director, STS', 'partners', 'partner', 'Former Project Director, STS', 1)")->execute(["Past Partner $sfx"]);
$pdo->prepare("INSERT INTO team (name, role, active) VALUES (?, 'Former Chief Technology Officer', 1)")->execute(["Inferred Partner $sfx"]);
/* $quiet is asked for but not yet published: the state, not a missing row, must keep its partner off. */
$pdo->prepare('DELETE FROM work_project_public WHERE project_id = ?')->execute([$quiet]);
$pdo->prepare("INSERT INTO work_project_public (project_id, state, asked_by, asked_at) VALUES (?, 'asked', ?, ?)")->execute([$quiet, $lead['id'], gmdate('Y-m-d H:i:s')]);
PublicProjects::forgetPartners();
$stsNames = array_column(PublicProjects::partnersAll($pdo, 'sts'), 'name');
ck('partners: a project lists the partners its published records name', in_array("Safe Partner $sfx", $stsNames, true) && in_array("Past Partner $sfx", $stsNames, true));
ck('partners: …never one only an unpublished record names', !in_array("Unseen Partner $sfx", array_column(PublicProjects::partnersAll($pdo), 'name'), true));
ck('partners: …and not on another project\'s page', !in_array("Safe Partner $sfx", array_column(PublicProjects::partnersAll($pdo, 'techhome'), 'name'), true));
ck('partners: a person is matched to their records by name, case and spacing aside', count(PublicProjects::partneredBy($pdo, '  past  PARTNER ' . $sfx)) === 1);
ck('partners: "Former …" with no body set is placed under Partners, not the office once held',
   av_team_placement(['role' => 'Former Chief Technology Officer', 'tier' => 'volunteer'])['group'] === 'partners');
$_SERVER['REQUEST_URI'] = '/projects/sts/';
$html = render_page(AV_ROOT . '/projects/sts/index.php');
ck('partners: the project page shows its partners with what they did', str_contains($html, 'Who has partnered with STS') && str_contains($html, "Safe Partner $sfx") && str_contains($html, 'Ran the drama workshop.'));
ck('partners: …real partners, never matched to a People profile by name', !(bool) preg_match('~href="/people/[^"]*"[^>]*>Past Partner ~', $html) && str_contains($html, "Past Partner $sfx") && !str_contains($html, "Unseen Partner $sfx"));
ck('partners: …each labelled by what it is (Individual, Company…)', str_contains($html, '<p class="avpj-ptn-k">Individual</p>'));
ck('partners: …and the page holds no PHP error', !str_contains($html, 'render_page: threw') && !str_contains($html, 'Warning:'));
$html = render_page(AV_ROOT . '/projects/techhome/index.php');
ck('partners: a project with none says how to become one', str_contains($html, 'No partner is on a published Techome record yet'));
$html = render_page(AV_ROOT . '/people/index.php');
ck('people: Partners lists the people placed there, without project records matched by name', str_contains($html, 'id="ppl-g-partners"') && str_contains($html, "Past Partner $sfx")
   && !str_contains($html, 'Partnered on') && str_contains($html, "Inferred Partner $sfx"));
/* Staff make someone a partner from the Studio's profile editor (ProfileAdmin::save, body partners). */
$made = ProfileAdmin::save($pdo, ['name' => "Studio Partner $sfx", 'role' => 'Partner', 'tier' => 'volunteer', 'body' => 'partners', 'office' => 'partner'], "qa-$sfx@example.org");
$html = render_page(AV_ROOT . '/people/index.php');
ck('people: someone the Studio places under Partners shows under Partners', $made['ok'] && (bool) preg_match('~id="ppl-g-partners".*Studio Partner ' . $sfx . '~s', $html));
$idx = (string) file_get_contents(AV_ROOT . '/admin/index.php'); $js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
$bodySel = (string) (preg_match('~<select id="p_body">.*?</select>~s', render_page(AV_ROOT . '/admin/index.php') ?: $idx, $bm) ? $bm[0] : '');
ck('people: in the Studio, Partners is a Body to choose, like Registered Trustees',
   str_contains($bodySel, '<option value="trustees">Registered Trustees</option>') && str_contains($bodySel, '<option value="partners">Partners</option>') && !str_contains($idx, 'pPartnerBtn'));
ck('people: …and choosing it picks its one office, Partner, as Trustees picks Trustee', (bool) preg_match("~if \\(only\\.length === 1 && !sel\\.value\\) sel\\.value = only\\[0\\]\\.value;~", $js));
if ($made['ok']) $pdo->prepare('DELETE FROM team WHERE id = ?')->execute([$made['id']]);
/* Partners are people whose time with us has ended, but the pages never say so ("past member", "former member", "from outside"). */
$ptnSec = (string) (preg_match('~<section[^>]*id="ppl-g-partners".*?</section>~s', $html, $mm) ? $mm[0] : '');
$stsHtml = render_page(AV_ROOT . '/projects/sts/index.php');
$says = fn(string $h) => (bool) preg_match('~past member|former member|from outside~i', strip_tags($h));
ck('partners: the People page\'s Partners section never calls them past or former members', $ptnSec !== '' && !$says($ptnSec) && str_contains($ptnSec, '<p class="ppl-ptn-k">Partner</p>'));
ck('partners: …nor does a project page, nor the Partners filter\'s description', !$says($stsHtml) && !$says(AV_TEAM_STRUCTURE['partners']['desc']));
if ($keepUri === null) unset($_SERVER['REQUEST_URI']); else $_SERVER['REQUEST_URI'] = $keepUri;

/* ── withdrawing ──────────────────────────────────────────────────────── */
$r = PublicProjects::decide($pdo, $pid, 'withdraw', 'no', $staff['email']);
ck('publicprojects: withdrawing needs a reason', !$r['ok'] && PublicProjects::isPublished($pdo, $pid));
$r = PublicProjects::decide($pdo, $pid, 'withdraw', 'A partner asked us to take it down.', $staff['email']);
ck('publicprojects: staff withdraw it with a reason', $r['ok'] && PublicProjects::record($pdo, $pid) === null);
ck('publicprojects: …audited', $audits('project_withdraw', $pid) === 1);
ck('publicprojects: …and it leaves the cards', !in_array($pid, array_column(PublicProjects::cards($pdo, '', 1000), 'id'), true));

/* ── the Studio and the portal ────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('/\$managementOnly = \[(.*?)\];/s', $api, $mo);
foreach (['project_records', 'project_record_decide', 'gallery_album_save', 'gallery_photo_add', 'gallery_photo_remove', 'gallery_album_hide'] as $a) {
    ck("publicprojects: $a is management-only in the Studio", str_contains($mo[1] ?? '', "'$a'"));
}
$dec = substr($api, (int) strpos($api, "case 'project_record_decide':"), 900);
ck('publicprojects: the Studio refuses own-record before deciding', strpos($dec, 'PublicProjects::ownBlocks(') !== false && strpos($dec, 'PublicProjects::ownBlocks(') < strpos($dec, 'PublicProjects::decide('));
$portal = (string) file_get_contents(AV_ROOT . '/portal/projects.php');
ck('publicprojects: the portal asks and shows evidence through the lib', str_contains($portal, "case 'publish_ask':") && str_contains($portal, 'PublicProjects::showEvidence('));
ck('publicprojects: the portal checks CSRF before any action', strpos($portal, 'av_csrf_require();') < strpos($portal, "case 'publish_ask':"));

/* ── Studio-added and never-asked projects can be published (P45) ─────── */
$org = (int) (WorkProjects::create($pdo, $lead['id'], ['title' => "Across $sfx", 'parent_id' => 0, 'summary' => $summary, 'starts_on' => '2026-03-01'])['id'] ?? 0);
ck('publicprojects: a project nobody asked about is in "Not public yet"', in_array($org, array_column(PublicProjects::queue($pdo, 'draft'), 'id'), true)
   && !in_array($org, array_column(PublicProjects::queue($pdo, 'asked'), 'id'), true));
$row = array_values(array_filter(PublicProjects::queue($pdo, 'draft'), static fn($x) => $x['id'] === $org))[0] ?? [];
ck('publicprojects: …its row says what publishing needs, ticked or not', ($row['state_label'] ?? '') === 'Not public yet'
   && array_column($row['checks'] ?? [], 'ok', 'key') === ['live' => true, 'summary' => true, 'done' => false] && str_contains((string) $row['ready'], 'event'));
$before = PublicProjects::tabCounts($pdo);
ProjectActivity::saveEvent($pdo, $org, $lead['id'], ['title' => 'Kick-off', 'kind' => 'meeting', 'on_date' => '2026-03-02', 'place' => 'Ikeja', 'summary' => '', 'attendance' => 9]);
ck('publicprojects: "Across Afrovanguard" with a summary and an event is ready', PublicProjects::readiness($pdo, $org) === null);
$r = PublicProjects::decide($pdo, $org, 'publish', '', $mem['email']);
ck('publicprojects: staff publish it straight from "Not public yet"', $r['ok'] && PublicProjects::isPublished($pdo, $org));
ck('publicprojects: …it shows on the projects page under Across Afrovanguard', in_array($org, array_column(PublicProjects::cards($pdo, 'org', 10000), 'id'), true));
$after = PublicProjects::tabCounts($pdo);
ck('publicprojects: …and moves from one tab count to the other', $after['draft'] === $before['draft'] - 1 && $after['published'] === $before['published'] + 1
   && !in_array($org, array_column(PublicProjects::queue($pdo, 'draft'), 'id'), true));
$arch = (int) (WorkProjects::create($pdo, $lead['id'], ['title' => "Old $sfx", 'summary' => $summary])['id'] ?? 0);
$pdo->prepare("UPDATE work_projects SET status = 'archived' WHERE id = ?")->execute([$arch]);
ck('publicprojects: an archived project is not offered for publishing', !in_array($arch, array_column(PublicProjects::queue($pdo, 'draft'), 'id'), true));
$pdo->prepare("INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?, 'Done', 'meeting', '2026-01-05', '', '', 0, ?, ?)")->execute([$arch, $lead['id'], gmdate('Y-m-d H:i:s')]);
$r = PublicProjects::decide($pdo, $arch, 'publish', '', $mem['email']);
ck('publicprojects: …nor published, even with a summary and an event', !$r['ok'] && str_contains($r['error'], 'archived') && !PublicProjects::isPublished($pdo, $arch));
$noSum = (int) (WorkProjects::create($pdo, $lead['id'], ['title' => "Bare $sfx"])['id'] ?? 0);
ck('publicprojects: a draft that is not ready is refused when staff try', !PublicProjects::decide($pdo, $noSum, 'publish', '', $mem['email'])['ok'] && !PublicProjects::isPublished($pdo, $noSum));
ck('publicprojects: somebody on a draft never publishes it', PublicProjects::decide($pdo, $noSum, 'publish', '', $lead['email'])['code'] === 'own_record');

$add = substr($api, (int) strpos($api, "case 'project_add':"), 4000);
ck('publicprojects: "Publish when added" uses decide() with the acting staff member, after the project is created',
   strpos($add, 'WorkProjects::createFor(') < strpos($add, "PublicProjects::decide(Database::pdo(), (int) \$r['id'], 'publish', '', av_admin_actor())") && str_contains($add, "!empty(\$body['publish'])"));
ck('publicprojects: the records list returns the tab counts', str_contains($api, "'counts' => PublicProjects::tabCounts(\$prPdo)"));
$studioPage = (string) file_get_contents(AV_ROOT . '/admin/index.php');
ck('publicprojects: the form says the same summary minimum (the page shows it before the options load)', substr_count($studioPage, '<span class="pa-sum-min">' . PublicProjects::SUMMARY_MIN . '</span>') === 2);

/* ── Covers (owner, 2026-12-19): no borrowed photo repeated across cards ── */
$cv = ['id' => 13, 'status' => 'completed', 'status_label' => 'Completed', 'starts_on' => '2019-04-01', 'ends_on' => '2019-04-30', 'initiative' => ['abbr' => 'Afrovanguard'], 'cover' => null];
$made = PublicProjects::coverHtml($cv);
ck('publicprojects: a record with no photo gets a made cover, not a stock photo', str_contains($made, 'rc-made rc-made--t1') && !str_contains($made, '<img') && str_contains($made, '>2019<'));
ck('publicprojects: neighbouring records differ in tone', PublicProjects::tone(13) !== PublicProjects::tone(14) && PublicProjects::tone(-1) >= 0);
ck('publicprojects: a span across years reads 2019–21', PublicProjects::years('2019-01-01', '2021-06-30') === '2019–21' && PublicProjects::years('', '2020-02-01') === '2020' && PublicProjects::years('', '') === '');
$own = PublicProjects::coverHtml(['cover' => ['url' => '/uploads/x.jpg']] + $cv);
ck('publicprojects: its own photo wins', str_contains($own, '<img src="/uploads/x.jpg"') && !str_contains($own, 'rc-made'));
ck('publicprojects: escaped', !str_contains(PublicProjects::coverHtml(['initiative' => ['abbr' => '<b>']] + $cv), '<b>'));
$rjs = (string) file_get_contents(AV_ROOT . '/assets/site/records.js');
ck('publicprojects: the /projects/ cards draw the same cover', str_contains($rjs, "'rc-pic rc-made rc-made--t'") && !str_contains($rjs, '(inits[c.initiative.slug] || {}).img'));
ck('publicprojects: the ledger leaves out "completed" when every project is', str_contains($rjs, "dd.getAttribute('data-k') === 'completed' && v >= Number(ledger.projects || 0)"));
foreach (['lib/avpj.php', 'projects/partners/index.php'] as $f) ck("publicprojects: $f uses the shared cover", str_contains((string) file_get_contents(AV_ROOT . '/' . $f), 'PublicProjects::coverHtml('));
ck('publicprojects: a record page never falls back to a stock photo', !str_contains((string) file_get_contents(AV_ROOT . '/projects/record.php'), "?: (\$i['img'] ?: '/Images/career1.png')"));
